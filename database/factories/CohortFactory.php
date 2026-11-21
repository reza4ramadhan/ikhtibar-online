<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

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
