<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WellnessCheckin;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WellnessCheckin> */
class WellnessCheckinFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'local_date' => now()->startOfDay()->subDays($this->next())->toDateString(),
            'sleep_s' => fake()->numberBetween(5, 9) * 3600,
            'sleep_quality' => fake()->numberBetween(1, 5),
            'fatigue' => fake()->numberBetween(1, 5),
            'soreness' => fake()->numberBetween(1, 5),
            'stress' => fake()->numberBetween(1, 5),
            'mood' => fake()->numberBetween(1, 5),
            'resting_hr' => fake()->numberBetween(42, 62),
            'hrv_rmssd_ms' => fake()->randomFloat(1, 30, 110),
            'weight_kg' => fake()->randomFloat(1, 60, 85),
            'flags' => ['travel' => false],
        ];
    }

    /** A morning where only sleep was logged: everything else unanswered (null), never 0. */
    public function sparse(): static
    {
        return $this->state(fn () => [
            'sleep_quality' => null, 'fatigue' => null, 'soreness' => null, 'stress' => null,
            'mood' => null, 'resting_hr' => null, 'hrv_rmssd_ms' => null, 'weight_kg' => null, 'flags' => null,
        ]);
    }
}
