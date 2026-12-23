<?php

namespace Database\Factories;

use App\Models\AiJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiJob> */
class AiJobFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'meal_parse',
            'status' => 'queued',
            'provider' => 'api_key',
            'model' => 'sonnet',
            'effort' => 'medium',
        ];
    }

    public function succeeded(): static
    {
        return $this->state(fn () => [
            'status' => 'succeeded',
            'result' => ['ok' => true],
            'input_tokens' => 2000,
            'output_tokens' => 400,
            'cost_usd' => '0.012000',
            'attempts' => 1,
            'started_at' => now()->subSeconds(20),
            'finished_at' => now(),
        ]);
    }
}
