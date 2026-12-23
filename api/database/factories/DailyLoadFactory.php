<?php

namespace Database\Factories;

use App\Models\DailyLoad;
use App\Models\User;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DailyLoad> */
class DailyLoadFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $ctl = fake()->randomFloat(1, 20, 70);
        $atl = fake()->randomFloat(1, 15, 90);

        return [
            'user_id' => User::factory(),
            'local_date' => now()->startOfDay()->subDays($this->next())->toDateString(),
            'load' => fake()->randomFloat(1, 0, 150),
            'activity_count' => 1,
            'unloaded_count' => 0,
            'ctl' => $ctl,
            'atl' => $atl,
            'tsb' => round($ctl - $atl, 1),
            'acwr' => fake()->randomFloat(2, 0.6, 1.6),
            'computed_at' => now(),
        ];
    }
}
