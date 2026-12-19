<?php

namespace Database\Factories;

use App\Models\Cohort;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Cohort> */
class CohortFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Kelas '.fake()->unique()->bothify('1#-?'),
            'academic_year' => '2026-2027',
        ];
    }
}
