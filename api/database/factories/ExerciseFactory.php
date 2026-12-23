<?php

namespace Database\Factories;

use App\Models\Exercise;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Exercise> */
class ExerciseFactory extends Factory
{
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 1_000_000);

        return [
            'slug' => "Synthetic_Exercise_{$n}",
            'name_en' => "Synthetic Exercise {$n}",
            'name_sr' => null,
            'aliases' => [],
            'category' => 'strength',
            'equipment' => 'barbell',
            'metric' => 'weight_reps',
            'pattern' => 'cucanj',
            'primary_muscles' => ['quadriceps'],
            'secondary_muscles' => ['glutes'],
            'source' => 'synthetic',
        ];
    }
}
