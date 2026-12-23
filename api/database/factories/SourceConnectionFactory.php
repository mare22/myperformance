<?php

namespace Database\Factories;

use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Synthetic connections; nothing here ever reaches Strava or Garmin. The default is a live Strava
 * connection; garmin() a live Garmin one.
 *
 * @extends Factory<SourceConnection>
 */
class SourceConnectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'strava',
            'external_account_id' => (string) fake()->unique()->numberBetween(1_000_000, 99_999_999),
            'access_token' => 'synthetic-'.Str::random(32),
            'credential' => 'synthetic-'.Str::random(32),
            'expires_at' => now()->addHours(6),
            'scopes' => ['read', 'activity:read_all'],
            'connected_at' => now(),
        ];
    }

    public function garmin(): static
    {
        return $this->state(fn () => [
            'provider' => 'garmin',
            'external_account_id' => (string) Str::uuid(),
            'access_token' => 'synthetic-jwt-'.Str::random(32),
            'credential' => 'synthetic-key-'.Str::random(32),
            'expires_at' => now()->addHours(24),
            'scopes' => [],
        ]);
    }

    public function disconnected(): static
    {
        return $this->state(fn () => ['access_token' => null, 'credential' => null, 'disconnected_at' => now()]);
    }
}
