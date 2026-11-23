<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class PeriodFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'KALDIK Periode '.fake()->numberBetween(1, 6),
            'academic_year' => '2026-2027',
            'is_active' => true,
        ];
    }
}
