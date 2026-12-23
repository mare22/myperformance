<?php

namespace Database\Factories;

use App\Models\Exercise;
use App\Models\User;
use App\Models\UserExercise;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A movement in a user's book, linked to a synthetic catalogue entry. @extends Factory<UserExercise> */
class UserExerciseFactory extends Factory
{
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 1_000_000);

        return [
            'user_id' => User::factory(),
            'exercise_id' => Exercise::factory(),
            'key' => "synthetic-lift-{$n}",
            'name' => "Synthetic lift {$n}",
            'aliases' => [],
            'metric' => 'weight_reps',
            'pattern' => 'cucanj',
            'source' => 'athlete',
        ];
    }
}
