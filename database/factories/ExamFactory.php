<?php

namespace Database\Factories;

use App\Enums\ExamStatus;
use App\Models\Cohort;
use App\Models\Exam;
use App\Models\Subject;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Exam> */
class ExamFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->randomElement(['Aqidah I', 'Fiqih Ibadah']).' — UTS',
            'exam_label' => 'UTS',
            'subject_id' => Subject::factory(),
            'cohort_id' => Cohort::factory(),
            'created_by' => User::factory(),
            'duration_minutes' => 90,
            'shuffle_questions' => false,
            'shuffle_options' => false,
        ];
    }

    public function status(ExamStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }

    public function ready(): static
    {
        return $this->status(ExamStatus::Ready);
    }

    public function open(?CarbonImmutable $startedAt = null): static
    {
        return $this->state(fn () => [
            'status' => ExamStatus::Open,
            'started_at' => $startedAt ?? CarbonImmutable::now(),
        ]);
    }
}
