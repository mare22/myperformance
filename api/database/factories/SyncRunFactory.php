<?php

namespace Database\Factories;

use App\Models\SyncRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SyncRun> */
class SyncRunFactory extends Factory
{
    public function definition(): array
    {
        $started = now()->subMinutes(fake()->numberBetween(5, 600));

        return [
            'user_id' => User::factory(),
            'source' => 'import',
            'mode' => 'incremental',
            'status' => 'ok',
            'started_at' => $started,
            'finished_at' => $started->copy()->addSeconds(fake()->numberBetween(2, 120)),
            'counts' => ['activities' => fake()->numberBetween(0, 20)],
        ];
    }
}
