<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\Split;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Split> */
class SplitFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $speed = fake()->randomFloat(3, 2.5, 4.8);

        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'split_index' => $this->next(),
            'distance_m' => 1000.0,
            'elapsed_time_s' => (int) round(1000 / $speed),
            'moving_time_s' => (int) round(1000 / $speed),
            'elevation_difference_m' => fake()->randomFloat(1, -20, 20),
            'avg_speed_mps' => $speed,
            'avg_gap_speed_mps' => round($speed * fake()->randomFloat(3, 0.97, 1.05), 3),
            'avg_hr' => fake()->randomFloat(1, 125, 170),
        ];
    }
}
