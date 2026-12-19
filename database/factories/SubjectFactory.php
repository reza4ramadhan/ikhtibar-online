<?php

namespace Database\Factories;

use App\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Subject> */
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
