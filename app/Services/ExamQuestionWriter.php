<?php

namespace App\Services;

use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Exceptions\QuestionLockedException;
use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\QuestionImport\QuestionImporter;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Menyimpan daftar soal dari editor (G-05). Kunci jawaban (`is_correct`) ditulis
 * eksplisit di sini karena sengaja tidak fillable. Aturan edit-lock tetap ditegakkan
 * oleh model (QuestionLockedException).
 *
 * Bentuk state per soal:
 * ['id' => ?int, 'type' => mcq|true_false|info, 'body' => string, 'points' => numeric,
 *  'options' => [['id' => ?int, 'body' => string, 'is_correct' => bool], ...],   // mcq
 *  'tf_answer' => 'true'|'false',                                                 // true_false
 *  'status' => 'draft'|'approved']   // draf impor AI; 'approved' di state = disetujui pengajar
 *
 * Draf impor AI (GUIDE §10) hanya berubah menjadi `approved` lewat state ini, dan tercatat
 * di audit log. Soal yang belum pernah dimuat editor (mis. hasil impor yang selesai saat guru
 * sedang mengedit) tidak dihapus, tetapi dipindah ke akhir daftar.
 *
 * @phpstan-type OptionState array{id: int|null, body: string, is_correct: bool}
 * @phpstan-type QuestionState array{id: int, type: string, body: string, points: float, options: list<OptionState>, tf_answer: 'true'|'false'|null, status: string, ai_confidence: float|null, ai_notes: string|null}
 */
class ExamQuestionWriter
{
    /** @return list<QuestionState> state untuk form */
    public function toState(Exam $exam): array
    {
        return $exam->questions()->with('options')->get()->map(fn (Question $q) => [
            'id' => $q->id,
            'type' => $q->type->value,
            'body' => $q->body,
            'points' => (float) $q->points,
            'options' => $q->type === QuestionType::Mcq
                ? $q->options->map(fn (QuestionOption $o) => [
                    'id' => $o->id, 'body' => $o->body, 'is_correct' => $o->is_correct,
                ])->values()->all()
                : [],
            'tf_answer' => $q->type === QuestionType::TrueFalse
                ? ($q->options->firstWhere('is_correct', true)?->body === 'Salah' ? 'false' : 'true')
                : null,
            'status' => $q->status->value,
            'ai_confidence' => $q->ai_confidence === null ? null : (float) $q->ai_confidence,
            'ai_notes' => $q->ai_notes,
        ])->values()->all();
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $state
     * @param  list<int>|null  $knownIds  id soal yang dimuat editor; null = semua soal ujian
     */
    public function sync(Exam $exam, array $state, User $author, ?array $knownIds = null): void
    {
        if (! $exam->questionsEditable()) {
            throw new QuestionLockedException;
        }

        DB::transaction(function () use ($exam, $state, $author, $knownIds) {
            $existing = $exam->questions()->with('options')->get()->keyBy('id');
            $keep = [];

            foreach (array_values($state) as $order => $item) {
                $type = QuestionType::from($item['type'] ?? 'mcq');
                $question = isset($item['id']) ? $existing->get((int) $item['id']) : null;
                if ($question === null) {
                    $question = new Question;
                    $question->exam()->associate($exam);
                    $question->created_by = $author->id;
                    // Salinan (Duplikat) dari draf AI tetap draf sampai disetujui.
                    $question->status = ($item['status'] ?? 'approved') === 'draft' ? QuestionStatus::Draft : QuestionStatus::Approved;
                }
                $approving = $question->exists && $question->status === QuestionStatus::Draft
                    && ($item['status'] ?? 'draft') === 'approved';
                if ($approving) {
                    $question->status = QuestionStatus::Approved;
                    $question->approved_by = $author->id;
                    $question->approved_at = CarbonImmutable::now();
                }
                $question->fill([
                    'type' => $type,
                    'body' => (string) ($item['body'] ?? ''),
                    'points' => $type === QuestionType::Info ? 0 : (float) ($item['points'] ?? 1),
                    'sort_order' => $order,
                ]);
                $question->setRelation('exam', $exam);
                $question->save();
                $keep[] = $question->id;

                $this->syncOptions($question, $type, $item);

                if ($approving) {
                    Audit::log('question.approved', $question, [
                        'exam_id' => $exam->id,
                        'import_batch_id' => $question->import_batch_id,
                        'ai_confidence' => $question->ai_confidence === null ? null : (float) $question->ai_confidence,
                    ]);
                }
            }

            // Soal yang belum dimuat editor: tetap ada, di akhir daftar.
            $unseen = $knownIds === null ? new EloquentCollection : $existing->except($keep)->except($knownIds);
            $order = count($keep);
            foreach ($unseen->sortBy('sort_order') as $q) {
                $q->setRelation('exam', $exam);
                $q->sort_order = $order++;
                $q->save();
            }

            $existing->except($keep)->except($unseen->modelKeys())->each(function (Question $q) use ($exam) {
                $q->setRelation('exam', $exam);
                $q->options->each->delete();
                $q->delete();
            });
        });

        app(QuestionImporter::class)->settle($exam);
    }

    /**
     * @param  array<string, mixed>  $item  satu soal dari state editor
     */
    private function syncOptions(Question $question, QuestionType $type, array $item): void
    {
        $wanted = match ($type) {
            QuestionType::Info => [],
            QuestionType::TrueFalse => [
                ['body' => 'Benar', 'is_correct' => ($item['tf_answer'] ?? 'true') === 'true'],
                ['body' => 'Salah', 'is_correct' => ($item['tf_answer'] ?? 'true') === 'false'],
            ],
            QuestionType::Mcq => array_values($item['options'] ?? []),
        };

        $existing = $question->options()->get()->keyBy('id');
        $keep = [];
        foreach ($wanted as $i => $o) {
            // Untuk benar/salah, pakai ulang opsi berdasarkan urutan.
            $option = $type === QuestionType::TrueFalse
                ? $existing->values()->get($i)
                : (isset($o['id']) ? $existing->get((int) $o['id']) : null);
            $option ??= $question->options()->make();
            $option->fill(['body' => (string) ($o['body'] ?? ''), 'sort_order' => $i]);
            $option->is_correct = (bool) ($o['is_correct'] ?? false);
            $option->setRelation('question', $question);
            $option->save();
            $keep[] = $option->id;
        }

        $existing->except($keep)->each(function (QuestionOption $o) use ($question) {
            $o->setRelation('question', $question);
            $o->delete();
        });
    }
}
