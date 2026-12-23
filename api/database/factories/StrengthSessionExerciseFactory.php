<?php

namespace Database\Factories;

use App\Models\StrengthSession;
use App\Models\StrengthSessionExercise;
use App\Models\UserExercise;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StrengthSessionExercise> */
class StrengthSessionExerciseFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'strength_session_id' => $this->parentFor(StrengthSession::class),
            'user_id' => $this->userOf(StrengthSession::class, 'strength_session_id'),
            'user_exercise_id' => fn (array $a) => UserExercise::factory()->state(['user_id' => $a['user_id']]),
            'position' => $this->next(),
            'line' => 'synthetic squat 3x5 80',
            'name' => 'Synthetic squat',
            'metric' => 'weight_reps',
            'basis' => 'text',
        ];
    }
}
