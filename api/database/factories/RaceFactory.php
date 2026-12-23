<?php

namespace Database\Factories;

use App\Models\Race;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Race> */
class RaceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'slug' => 'synthetic-race-'.fake()->unique()->numberBetween(1, 1_000_000),
            'name' => 'Synthetic Half Marathon',
            'local_date' => now()->addMonths(3)->toDateString(),
            'start_time' => '09:00',
            'sport_type' => 'Run',
            'distance_m' => 21097.5,
            'elevation_gain_m' => 80.0,
            'priority' => 'A',
            'status' => 'planned',
        ];
    }

    /** Last one standing: no predictable finish time. */
    public function backyard(): static
    {
        return $this->state(fn () => [
            'name' => 'Synthetic Backyard Ultra',
            'format' => 'backyard',
            'lap_distance_m' => 6706.0,
            'goal_laps' => 20,
            'distance_m' => 134120.0,
            'elevation_gain_m' => 0.0,
        ]);
    }
}
