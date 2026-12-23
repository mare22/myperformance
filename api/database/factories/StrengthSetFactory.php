<?php

namespace Database\Factories;

use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A weighted set; bodyweight() is weight_kg null, never 0. @extends Factory<StrengthSet> */
class StrengthSetFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $n = $this->next();

        return [
            'strength_session_exercise_id' => $this->parentFor(StrengthSessionExercise::class),
            'user_id' => $this->userOf(StrengthSessionExercise::class, 'strength_session_exercise_id'),
            'strength_session_id' => $this->columnOf(StrengthSessionExercise::class, 'strength_session_exercise_id', 'strength_session_id'),
            'user_exercise_id' => $this->columnOf(StrengthSessionExercise::class, 'strength_session_exercise_id', 'user_exercise_id'),
            'position' => $n,
            'set_index' => $n,
            'kind' => 'normal',
            'reps' => fake()->numberBetween(3, 12),
            'weight_kg' => fake()->randomElement([20.0, 40.0, 60.0, 80.0, 100.0]),
        ];
    }

    public function bodyweight(): static
    {
        return $this->state(fn () => ['weight_kg' => null]);
    }
}
