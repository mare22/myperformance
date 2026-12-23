<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\ActivityMetric;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ActivityMetric> */
class ActivityMetricFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $hrtss = fake()->randomFloat(1, 20, 160);

        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'gap_avg_speed_mps' => fake()->randomFloat(3, 2.6, 4.6),
            'decoupling_pct' => fake()->randomFloat(1, -2, 12),
            'efficiency_factor' => fake()->randomFloat(4, 0.015, 0.03),
            'hr_reserve_avg_pct' => fake()->randomFloat(1, 50, 85),
            'hrtss' => $hrtss,
            'trimp' => fake()->randomFloat(1, 20, 200),
            'intensity_factor' => fake()->randomFloat(3, 0.6, 1.0),
            'load' => $hrtss,
            'load_source' => 'hrtss',
            'elevation_loss_m' => fake()->randomFloat(1, 0, 400),
            'computed_at' => now(),
        ];
    }
}
