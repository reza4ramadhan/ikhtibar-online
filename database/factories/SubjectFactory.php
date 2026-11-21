<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SubjectFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('MP-###'),
            'name' => fake()->randomElement(['Aqidah I', 'Fiqih Ibadah', 'Hadits', 'Tafsir Tematik', 'Bahasa Arab II']),
        ];
    }
}
