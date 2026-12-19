<?php

namespace App\Filament\Resources\Exams\Pages;

use App\Contracts\QuestionExtractor;
use App\Enums\ImportStatus;
use App\Enums\QuestionStatus;
use App\Exceptions\QuestionLockedException;
use App\Filament\Resources\Exams\ExamResource;
use App\Filament\Resources\Exams\Pages\Concerns\InteractsWithExamEditor;
use App\Models\ImportBatch;
use App\Services\ExamQuestionWriter;
use App\Services\QuestionImport\QuestionImporter;
use App\Support\QuestionHtml;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;

/**
 * Langkah "2. Soal" (G-05): daftar soal di kiri, editor satu soal di kanan.
 * State disimpan di Livewire sampai "Simpan draf", lalu ditulis lewat ExamQuestionWriter.
 * "Teks Arab" dan "Teks soal" diedit terpisah, tetapi disimpan sebagai satu `body`
 * (QuestionHtml::splitArabic/joinArabic).
 *
 * @phpstan-type EditorOption array{id: int|null, body: string, is_correct: bool}
 * @phpstan-type EditorQuestion array{id: int|null, type: string, arabic: string, body: string, points: float|int|string, options: array<string, EditorOption>, tf_answer: string|null, status: string, ai_confidence: float|null, ai_notes: string|null}
 */
class EditExamQuestions extends Page
{
    use InteractsWithExamEditor;
    use InteractsWithRecord;

    protected static string $resource = ExamResource::class;

    protected static ?string $navigationLabel = '2. Soal';

    protected string $view = 'filament.exams.questions';

    /** @var array<string, EditorQuestion> kunci = id lokal yang stabil */
    public array $questions = [];

    #[Url(as: 'soal')]
    public ?string $selected = null;

    public bool $dirty = false;

    /** Pesan validasi terakhir, ditampilkan di dekat tombol (toast saja mudah terlewat). */
    public ?string $saveError = null;

    /** @var list<int> id soal yang dimuat editor; soal lain (hasil impor baru) tidak ikut terhapus saat simpan. */
    public array $knownIds = [];

    /** @var list<int> batch impor yang masih diproses, untuk mendeteksi yang baru selesai. */
    public array $pendingBatchIds = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->loadState();
        $this->pendingBatchIds = $this->exam()->importBatches()
            ->whereIn('status', [ImportStatus::Queued, ImportStatus::Processing])->pluck('id')->all();
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record !== null && Gate::allows('update', $record);
    }

    public function readOnly(): bool
    {
        return ! $this->exam()->questionsEditable();
    }

    private function loadState(): void
    {
        $previousIndex = $this->selected !== null ? array_search($this->selected, array_keys($this->questions), true) : false;

        $this->questions = [];
        $this->knownIds = [];
        foreach (app(ExamQuestionWriter::class)->toState($this->exam()) as $item) {
            $this->knownIds[] = $item['id'];
            $item['options'] = collect($item['options'])->mapWithKeys(fn ($o) => [Str::random(8) => $o])->all();
            [$item['arabic'], $item['body']] = QuestionHtml::splitArabic($item['body']);
            $this->questions[Str::random(8)] = $item;
        }

        $keys = array_keys($this->questions);
        $this->selected = match (true) {
            $previousIndex !== false && isset($keys[$previousIndex]) => $keys[$previousIndex],
            isset($this->questions[$this->selected ?? '']) => $this->selected,
            ctype_digit((string) $this->selected) && isset($keys[(int) $this->selected - 1]) => $keys[(int) $this->selected - 1],
            default => $keys[0] ?? null,
        };
        $this->dirty = false;
    }

    public function updated(string $name): void
    {
        if (str_starts_with($name, 'questions.')) {
            $this->dirty = true;
        }
    }

    public function select(string $key): void
    {
        if (isset($this->questions[$key])) {
            $this->selected = $key;
        }
    }

    public function add(string $type): void
    {
        abort_if($this->readOnly(), 403);
        abort_unless(in_array($type, ['mcq', 'true_false', 'info'], true), 422);

        $key = Str::random(8);
        $this->questions[$key] = [
            'id' => null,
            'type' => $type,
            'arabic' => '',
            'body' => '',
            'points' => $type === 'info' ? 0 : 1,
            'options' => $type === 'mcq'
                ? collect(range(1, 4))->mapWithKeys(fn () => [Str::random(8) => ['id' => null, 'body' => '', 'is_correct' => false]])->all()
                : [],
            'tf_answer' => $type === 'true_false' ? 'true' : null,
            'status' => 'approved',
            'ai_confidence' => null,
            'ai_notes' => null,
        ];
        $this->selected = $key;
        $this->dirty = true;
    }

    public function duplicate(string $key): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]), 403);

        $copy = $this->questions[$key];
        $copy['id'] = null;
        $copy['options'] = collect($copy['options'])->mapWithKeys(fn ($o) => [Str::random(8) => [...$o, 'id' => null]])->all();

        $new = Str::random(8);
        $result = [];
        foreach ($this->questions as $k => $q) {
            $result[$k] = $q;
            if ($k === $key) {
                $result[$new] = $copy;
            }
        }
        $this->questions = $result;
        $this->selected = $new;
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        abort_if($this->readOnly(), 403);

        $keys = array_keys($this->questions);
        $index = array_search($key, $keys, true);
        unset($this->questions[$key]);
        $keys = array_keys($this->questions);
        $this->selected = $keys[min((int) $index, count($keys) - 1)] ?? null;
        $this->dirty = true;
    }

    /** @param  list<string>  $order  kunci soal dalam urutan baru (dari drag) */
    public function reorder(array $order): void
    {
        abort_if($this->readOnly(), 403);

        $sorted = [];
        foreach ($order as $key) {
            if (isset($this->questions[$key])) {
                $sorted[$key] = $this->questions[$key];
            }
        }
        // Kunci yang tidak dikirim tetap ikut, di akhir.
        $this->questions = $sorted + $this->questions;
        $this->dirty = true;
    }

    /** Tombol ↑ / ↓ di kepala editor (G-05). */
    public function move(string $key, int $direction): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]), 403);

        $keys = array_keys($this->questions);
        $from = array_search($key, $keys, true);
        $to = $from + ($direction < 0 ? -1 : 1);
        if ($to < 0 || $to >= count($keys)) {
            return;
        }
        [$keys[$from], $keys[$to]] = [$keys[$to], $keys[$from]];
        $this->reorder($keys);
    }

    public function setKey(string $key, string $optionKey): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]['options'][$optionKey]), 403);

        foreach ($this->questions[$key]['options'] as $k => $option) {
            $this->questions[$key]['options'][$k]['is_correct'] = $k === $optionKey;
        }
        $this->dirty = true;
    }

    public function setTrueFalse(string $key, string $answer): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]), 403);

        $this->questions[$key]['tf_answer'] = $answer === 'false' ? 'false' : 'true';
        $this->dirty = true;
    }

    public function addOption(string $key): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]), 403);

        if (count($this->questions[$key]['options']) < 8) {
            $this->questions[$key]['options'][Str::random(8)] = ['id' => null, 'body' => '', 'is_correct' => false];
            $this->dirty = true;
        }
    }

    public function removeOption(string $key, string $optionKey): void
    {
        abort_if($this->readOnly(), 403);

        unset($this->questions[$key]['options'][$optionKey]);
        $this->dirty = true;
    }

    /**
     * "Setujui soal" untuk draf impor AI (GUIDE §10): hanya kalau soal sudah lengkap,
     * lalu langsung disimpan (dan tercatat di audit log lewat ExamQuestionWriter).
     */
    public function approve(string $key): void
    {
        abort_if($this->readOnly() || ! isset($this->questions[$key]), 403);
        if ($this->questions[$key]['status'] !== 'draft') {
            return;
        }

        $problems = $this->problemsFor($this->questions[$key]);
        if ($problems !== []) {
            $this->saveError = $this->labelFor($key).': lengkapi dulu ('.implode(', ', $problems).') sebelum disetujui.';
            Notification::make()->danger()->title('Belum bisa disetujui')->body($this->saveError)->send();

            return;
        }

        $this->questions[$key]['status'] = 'approved';
        if (! $this->persist()) {
            $this->questions[$key]['status'] = 'draft';
        }
    }

    public function importPdfAction(): Action
    {
        $extractor = app(QuestionExtractor::class);

        return Action::make('importPdf')
            ->label('Impor dari PDF')
            ->color('gray')
            ->visible(fn () => ! $this->readOnly())
            ->disabled(! $extractor->configured())
            ->tooltip($extractor->configured() ? null : 'Impor AI belum dikonfigurasi (DEEPSEEK_API_KEY)')
            ->modalHeading('Impor soal dari PDF')
            ->modalDescription('AI membaca PDF dan menyusun soal pilihan ganda dan benar/salah sebagai draf. Setiap soal wajib Anda periksa dan setujui; kunci dari AI hanya usulan. Biasanya selesai dalam 1–3 menit.')
            ->modalSubmitActionLabel('Unggah dan proses')
            ->schema([
                FileUpload::make('pdf')
                    ->label('File PDF soal')
                    ->disk('local')
                    ->directory('imports')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->maxSize(20 * 1024)
                    ->storeFileNamesIn('original_name')
                    ->helperText('PDF, maksimal 20 MB.')
                    ->required(),
            ])
            ->action(function (array $data, Action $action) {
                $exam = $this->exam();
                abort_if($this->readOnly(), 403);
                $this->authorize('update', $exam);
                $path = (string) $data['pdf'];

                $limiterKey = 'import-pdf:'.auth()->id();
                if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
                    Storage::disk('local')->delete($path);
                    Notification::make()->danger()->title('Terlalu banyak unggahan')
                        ->body('Batas 10 impor per jam. Coba lagi nanti.')->send();
                    $action->halt();
                }
                RateLimiter::hit($limiterKey, 3600);

                try {
                    $batch = app(QuestionImporter::class)->start($exam, $path, (string) ($data['original_name'] ?? 'soal.pdf'), auth()->user());
                } catch (QuestionLockedException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->pendingBatchIds[] = $batch->id;
                if ($batch->refresh()->status->isPending()) {
                    Notification::make()->success()->title('PDF diunggah')->body('Soal sedang dibaca AI. Draf akan muncul di daftar soal.')->send();
                } else {
                    // Queue `sync` (lokal/test): batch langsung selesai.
                    $this->pollImports();
                }
            });
    }

    /** Dipanggil wire:poll selama ada impor yang diproses. */
    public function pollImports(): void
    {
        if ($this->pendingBatchIds === []) {
            return;
        }

        $batches = $this->exam()->importBatches()->whereIn('id', $this->pendingBatchIds)->get();
        $finished = $batches->reject(fn (ImportBatch $b) => $b->status->isPending());
        $this->pendingBatchIds = $batches->filter(fn (ImportBatch $b) => $b->status->isPending())->pluck('id')->values()->all();

        $added = $finished->where('status', ImportStatus::NeedsReview)->sum('question_count');
        if ($added > 0) {
            if ($this->dirty) {
                Notification::make()->success()->title("{$added} soal hasil impor siap")
                    ->body('Tekan Simpan draf untuk memuatnya ke daftar soal.')->persistent()->send();
            } else {
                $this->loadState();
                Notification::make()->success()->title("{$added} soal hasil impor masuk sebagai draf")
                    ->body('Periksa dan setujui satu per satu.')->send();
            }
        }
        if ($finished->contains('status', ImportStatus::Failed)) {
            Notification::make()->danger()->title('Impor PDF gagal')->body('Lihat keterangan di atas daftar soal.')->send();
        }
    }

    public function dismissImport(int $batchId): void
    {
        $batch = $this->exam()->importBatches()->whereKey($batchId)->where('status', ImportStatus::Failed)->first();
        if ($batch !== null) {
            $batch->dismissed_at = CarbonImmutable::now();
            $batch->save();
        }
    }

    /**
     * Batch yang ditampilkan di atas daftar soal: sedang diproses, gagal, atau belum selesai ditinjau.
     *
     * @return Collection<int, ImportBatch>
     */
    public function visibleImports(): Collection
    {
        return $this->exam()->importBatches()
            ->whereNull('dismissed_at')
            ->whereIn('status', [ImportStatus::Queued, ImportStatus::Processing, ImportStatus::Failed, ImportStatus::NeedsReview])
            ->withCount(['questions as draft_count' => fn ($query) => $query->where('status', QuestionStatus::Draft)])
            ->latest('id')->limit(5)->get();
    }

    private function labelFor(string $key): string
    {
        $n = $this->numberFor($key);

        return $n ? 'Soal '.$n : 'Blok info';
    }

    public function saveAndContinue(): void
    {
        if ($this->persist()) {
            $this->redirect(ExamResource::getUrl('settings', ['record' => $this->exam()]));
        }
    }

    public function saveDraft(): void
    {
        $this->persist();
    }

    private function persist(): bool
    {
        abort_if($this->readOnly(), 403);
        $this->authorize('update', $this->exam());

        $validator = Validator::make(['questions' => array_values($this->questions)], [
            'questions' => ['array', 'max:300'],
            'questions.*.type' => ['required', Rule::in(['mcq', 'true_false', 'info'])],
            'questions.*.arabic' => ['nullable', 'string', 'max:20000'],
            'questions.*.body' => ['nullable', 'string', 'max:100000'],
            'questions.*.points' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'questions.*.options' => ['array', 'max:8'],
            'questions.*.options.*.body' => ['nullable', 'string', 'max:2000'],
            'questions.*.tf_answer' => ['nullable', Rule::in(['true', 'false'])],
            'questions.*.status' => ['nullable', Rule::in(['draft', 'approved'])],
        ], [], [
            'questions.*.arabic' => 'teks Arab',
            'questions.*.body' => 'teks soal',
            'questions.*.points' => 'poin',
            'questions.*.options' => 'opsi',
            'questions.*.options.*.body' => 'teks opsi',
            'questions.*.type' => 'jenis soal',
        ]);

        if ($validator->fails()) {
            $this->saveError = $this->readableError($validator->errors()->keys()[0], $validator->errors()->first());
            Notification::make()->danger()->title('Belum bisa disimpan')->body($this->saveError)->send();

            return false;
        }
        $this->saveError = null;

        try {
            $items = array_map(fn (array $q) => [
                ...$q,
                'body' => QuestionHtml::joinArabic($q['arabic'], $q['body']),
            ], array_values($this->questions));
            app(ExamQuestionWriter::class)->sync($this->exam(), $items, auth()->user(), $this->knownIds);
        } catch (QuestionLockedException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return false;
        }

        $this->exam()->refresh();
        $this->loadState();
        Notification::make()->success()->title('Draf disimpan')->send();

        return true;
    }

    /** "questions.3.options.1.body" → "Soal 4: teks opsi terlalu panjang…" supaya guru tahu soal mana. */
    private function readableError(string $key, string $message): string
    {
        if (preg_match('/^questions\.(\d+)\./', $key, $m)) {
            $qKey = array_keys($this->questions)[(int) $m[1]] ?? null;
            $n = $qKey ? $this->numberFor($qKey) : null;
            $label = $n ? 'Soal '.$n : 'Blok info';

            return $label.': '.preg_replace('/questions\.\d+\.(options\.\d+\.)?/', '', $message);
        }

        return $message;
    }

    /**
     * Masalah kelengkapan satu soal, dari state yang sedang diedit (untuk chip di daftar).
     *
     * @param  EditorQuestion  $q
     * @return list<string>
     */
    public function problemsFor(array $q): array
    {
        $hasText = QuestionHtml::hasContent($q['body']) || trim($q['arabic']) !== '';
        if ($q['type'] === 'info') {
            return $hasText ? [] : ['teks'];
        }
        $problems = [];
        if (! $hasText) {
            $problems[] = 'teks';
        }
        if ($q['type'] === 'mcq') {
            $options = collect($q['options']);
            if ($options->count() < 2 || $options->contains(fn ($o) => trim((string) $o['body']) === '')) {
                $problems[] = 'opsi';
            }
            if ($options->where('is_correct', true)->count() !== 1) {
                $problems[] = 'kunci';
            }
        }
        if ((float) $q['points'] <= 0) {
            $problems[] = 'poin';
        }

        return $problems;
    }

    /** Nomor tampilan: blok info tidak dinomori. */
    public function numberFor(string $key): ?int
    {
        $n = 0;
        foreach ($this->questions as $k => $q) {
            if ($q['type'] !== 'info') {
                $n++;
            }
            if ($k === $key) {
                return $q['type'] === 'info' ? null : $n;
            }
        }

        return null;
    }

    /**
     * Cuplikan di daftar soal: teks soal, atau teks Arab kalau teks soal kosong.
     *
     * @param  EditorQuestion  $q
     */
    public static function snippetFor(array $q, int $limit = 32): string
    {
        return QuestionHtml::snippet($q['body'], $limit)
            ?: QuestionHtml::snippet(QuestionHtml::joinArabic($q['arabic'], ''), $limit);
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            'true_false' => 'Benar/salah', 'info' => 'Blok info', default => 'Pilihan ganda',
        };
    }

    /** Arah baris (seperti dir="auto"): baris yang diawali huruf Arab ditampilkan RTL dengan Amiri. */
    public static function isRtl(string $line): bool
    {
        return (bool) preg_match('/^[^\p{L}]*[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $line);
    }
}
