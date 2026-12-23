<?php

namespace Database\Factories;

use App\Models\StrengthMax;
use App\Models\UserExercise;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StrengthMax> */
class StrengthMaxFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'user_exercise_id' => $this->parentFor(UserExercise::class),
            'user_id' => $this->userOf(UserExercise::class, 'user_exercise_id'),
            'local_date' => fake()->dateTimeBetween('-1 year', 'now')->format('Y-m-d'),
            'weight_kg' => fake()->randomElement([60.0, 80.0, 100.0, 120.0]),
            'reps' => 1,
            'tested' => true,
            'source' => 'athlete',
        ];
    }
}
