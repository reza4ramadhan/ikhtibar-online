<?php

namespace App\Services;

use App\Enums\QuestionType;
use App\Exceptions\QuestionLockedException;
use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Menyimpan daftar soal dari editor (G-05). Kunci jawaban (`is_correct`) ditulis
 * eksplisit di sini karena sengaja tidak fillable. Aturan edit-lock tetap ditegakkan
 * oleh model (QuestionLockedException).
 *
 * Bentuk state per soal:
 * ['id' => ?int, 'type' => mcq|true_false|info, 'body' => string, 'points' => numeric,
 *  'options' => [['id' => ?int, 'body' => string, 'is_correct' => bool], ...],   // mcq
 *  'tf_answer' => 'true'|'false']                                                 // true_false
 */
class ExamQuestionWriter
{
    /** @return array<int, array<string, mixed>> state untuk form */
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
        ])->values()->all();
    }

    /** @param  array<int|string, array<string, mixed>>  $state */
    public function sync(Exam $exam, array $state, User $author): void
    {
        if (! $exam->status->questionsEditable()) {
            throw new QuestionLockedException;
        }

        DB::transaction(function () use ($exam, $state, $author) {
            $existing = $exam->questions()->with('options')->get()->keyBy('id');
            $keep = [];

            foreach (array_values($state) as $order => $item) {
                $type = QuestionType::from($item['type'] ?? 'mcq');
                $question = isset($item['id']) ? $existing->get((int) $item['id']) : null;
                if ($question === null) {
                    $question = new Question;
                    $question->exam()->associate($exam);
                    $question->created_by = $author->id;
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
            }

            $existing->except($keep)->each(function (Question $q) {
                $q->setRelation('exam', $q->exam);
                $q->options->each->delete();
                $q->delete();
            });
        });
    }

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
