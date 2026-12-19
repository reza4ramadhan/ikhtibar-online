<?php

namespace Database\Factories;

use App\Models\Cohort;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Student> */
class StudentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'cohort_id' => Cohort::factory(),
            'roll_number' => fake()->unique()->numberBetween(1, 60000),
            'name' => fake()->firstNameMale(),
            'student_number' => fake()->unique()->numerify('SD-2026-####'),
            'is_active' => true,
        ];
    }
}
