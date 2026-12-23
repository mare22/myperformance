<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\Lap;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Lap> */
class LapFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $speed = fake()->randomFloat(3, 2.5, 4.8);

        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'lap_index' => $this->next(),
            'name' => 'Lap',
            'distance_m' => 1000.0,
            'elapsed_time_s' => (int) round(1000 / $speed),
            'moving_time_s' => (int) round(1000 / $speed),
            'avg_speed_mps' => $speed,
            'avg_hr' => fake()->randomFloat(1, 125, 170),
            'elevation_gain_m' => fake()->randomFloat(1, 0, 30),
        ];
    }
}
