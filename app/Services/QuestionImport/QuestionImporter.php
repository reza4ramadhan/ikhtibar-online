<?php

namespace App\Services\QuestionImport;

use App\Contracts\QuestionExtractor;
use App\Enums\ImportStatus;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Exceptions\QuestionLockedException;
use App\Jobs\ProcessImportBatch;
use App\Models\Exam;
use App\Models\ImportBatch;
use App\Models\Question;
use App\Models\User;
use App\Support\Audit;
use App\Support\QuestionHtml;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Alur impor soal dari PDF (GUIDE §10): unggah → import_batches (queued) → job memanggil
 * model → JSON divalidasi ketat → soal `draft` / `ai_import` → pengajar meninjau dan
 * menyetujui satu per satu di editor G-05. Tidak pernah mempublikasikan soal otomatis.
 *
 * @phpstan-import-type ImportedQuestion from ImportSchema
 */
class QuestionImporter
{
    /** SECURITY §6: PDF sumber dihapus setelah ditinjau, atau paling lama 30 hari. */
    public const KEEP_FILES_DAYS = 30;

    public function __construct(
        private readonly QuestionExtractor $extractor,
        private readonly ImportSchema $schema,
    ) {}

    /** @param  string  $storedPath  path di disk `local` (nama acak) */
    public function start(Exam $exam, string $storedPath, string $originalName, User $user): ImportBatch
    {
        if (! $exam->questionsEditable()) {
            Storage::disk('local')->delete($storedPath);

            throw new QuestionLockedException;
        }

        $batch = new ImportBatch;
        $batch->exam()->associate($exam);
        $batch->uploaded_by = $user->id;
        $batch->file_path = $storedPath;
        $batch->original_name = mb_substr($originalName, 0, 200);
        $batch->provider = $this->extractor->provider();
        $batch->model = $this->extractor->model();
        $batch->status = ImportStatus::Queued;
        $batch->save();

        Audit::log('import.uploaded', $exam, ['import_batch_id' => $batch->id, 'file' => $batch->original_name]);

        ProcessImportBatch::dispatch($batch->id);

        return $batch;
    }

    /**
     * Dipanggil oleh job. Mengembalikan true kalau gangguan sementara dan boleh dicoba lagi.
     */
    public function process(ImportBatch $batch, bool $canRetry = false): bool
    {
        if (! $batch->status->isPending()) {
            return false;
        }

        $batch->status = ImportStatus::Processing;
        $batch->save();

        $exam = $batch->exam;
        if (! $exam->questionsEditable()) {
            $this->fail($batch, 'Ujian sudah dimulai, jadi soal tidak bisa ditambahkan lagi.');

            return false;
        }

        $disk = Storage::disk('local');
        if ($batch->file_path === null || ! $disk->exists($batch->file_path)) {
            $this->fail($batch, 'File PDF tidak ditemukan. Unggah ulang.');

            return false;
        }

        try {
            $result = $this->extractor->extract($disk->path($batch->file_path), $batch->original_name);
            $batch->raw_response = $result->raw;
            $items = $this->schema->validate($result->decoded, $result->raw);
        } catch (ExtractionFailed $e) {
            if ($e->retryable && $canRetry) {
                $batch->status = ImportStatus::Queued;
                $batch->error = $e->getMessage().' Mencoba lagi otomatis…';
                $batch->save();

                return true;
            }
            $this->fail($batch, $e->getMessage(), $e->raw ?? $batch->raw_response);

            return false;
        }

        DB::transaction(function () use ($batch, $exam, $items) {
            $order = (int) $exam->questions()->max('sort_order') + 1;
            foreach ($items as $item) {
                $this->createDraft($batch, $exam, $item, $order++);
            }

            $batch->status = ImportStatus::NeedsReview;
            $batch->question_count = count($items);
            $batch->error = null;
            $batch->save();
        });

        Audit::log('import.processed', $exam, ['import_batch_id' => $batch->id, 'questions' => count($items)]);

        return false;
    }

    public function fail(ImportBatch $batch, string $message, ?string $raw = null): void
    {
        $batch->status = ImportStatus::Failed;
        $batch->error = mb_substr($message, 0, 2000);
        if ($raw !== null) {
            $batch->raw_response = $raw;
        }
        $batch->save();
        $this->deleteFile($batch);
    }

    /**
     * Setelah editor menyimpan: batch yang semua drafnya sudah disetujui atau dihapus
     * menjadi `done`, dan PDF sumbernya dihapus.
     */
    public function settle(Exam $exam): void
    {
        $exam->importBatches()->where('status', ImportStatus::NeedsReview)->get()
            ->each(function (ImportBatch $batch) {
                if (! $batch->questions()->where('status', QuestionStatus::Draft)->exists()) {
                    $batch->status = ImportStatus::Done;
                    $batch->save();
                    $this->deleteFile($batch);
                }
            });
    }

    /** Scheduler harian: hapus PDF sumber yang lebih tua dari 30 hari. */
    public function prune(): int
    {
        $count = 0;
        ImportBatch::query()
            ->whereNull('file_deleted_at')
            ->where('created_at', '<', now()->subDays(self::KEEP_FILES_DAYS))
            ->each(function (ImportBatch $batch) use (&$count) {
                $this->deleteFile($batch);
                $count++;
            });

        return $count;
    }

    public function deleteFile(ImportBatch $batch): void
    {
        if ($batch->file_deleted_at !== null) {
            return;
        }
        if ($batch->file_path !== null) {
            Storage::disk('local')->delete($batch->file_path);
        }
        $batch->file_deleted_at = CarbonImmutable::now();
        $batch->save();
    }

    /**
     * @param  ImportedQuestion  $item
     */
    private function createDraft(ImportBatch $batch, Exam $exam, array $item, int $order): void
    {
        $type = QuestionType::from($item['type']);

        $question = new Question;
        $question->exam()->associate($exam);
        $question->fill([
            'type' => $type,
            'body' => QuestionHtml::joinArabic($item['arabic'], $item['body'] === '' ? '' : QuestionHtml::fromPlainText($item['body'])),
            'points' => 1,
            'sort_order' => $order,
        ]);
        // Kolom berikut sengaja tidak fillable.
        $question->status = QuestionStatus::Draft;
        $question->source = QuestionSource::AiImport;
        $question->import_batch_id = $batch->id;
        $question->ai_confidence = $item['confidence'];
        $question->ai_notes = $item['notes'] === '' ? null : $item['notes'];
        $question->created_by = $batch->uploaded_by;
        $question->save();

        $options = $type === QuestionType::TrueFalse
            ? [
                ['body' => 'Benar', 'is_correct' => $item['options'][0]['is_correct'] ?? false],
                ['body' => 'Salah', 'is_correct' => $item['options'][1]['is_correct'] ?? false],
            ]
            : $item['options'];

        foreach ($options as $i => $o) {
            $option = $question->options()->make(['body' => $o['body'], 'sort_order' => $i]);
            $option->is_correct = $o['is_correct'];
            $option->setRelation('question', $question);
            $option->save();
        }
    }
}
