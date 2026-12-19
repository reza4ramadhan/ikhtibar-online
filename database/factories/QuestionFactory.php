<?php

namespace Database\Factories;

use App\Enums\QuestionType;
use App\Models\Exam;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * mcq() dan trueFalse() membuat opsi; opsi pertama yang benar kecuali
 * $correctIndex diberikan.
 *
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'exam_id' => Exam::factory(),
            'type' => QuestionType::Mcq,
            'body' => fake()->sentence().'?',
            'points' => 1,
            'sort_order' => 0,
            'created_by' => User::factory(),
        ];
    }

    public function mcq(int $optionCount = 4, int $correctIndex = 0): static
    {
        return $this->state(['type' => QuestionType::Mcq])
            ->afterCreating(function (Question $q) use ($optionCount, $correctIndex) {
                for ($i = 0; $i < $optionCount; $i++) {
                    $o = $q->options()->make(['body' => 'Opsi '.chr(65 + $i), 'sort_order' => $i]);
                    $o->is_correct = $i === $correctIndex;
                    $o->save();
                }
            });
    }

    public function trueFalse(bool $answerIsTrue = true): static
    {
        return $this->state(['type' => QuestionType::TrueFalse])
            ->afterCreating(function (Question $q) use ($answerIsTrue) {
                foreach ([['Benar', $answerIsTrue], ['Salah', ! $answerIsTrue]] as $i => [$body, $correct]) {
                    $o = $q->options()->make(['body' => $body, 'sort_order' => $i]);
                    $o->is_correct = $correct;
                    $o->save();
                }
            });
    }

    public function info(): static
    {
        return $this->state(['type' => QuestionType::Info, 'body' => 'Petunjuk umum', 'points' => 0]);
    }
}
