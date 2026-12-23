<?php

namespace Database\Factories;

use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A pending gym sentence with no activity; ->for($gymActivity) links one. @extends Factory<StrengthSession> */
class StrengthSessionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'local_date' => fake()->dateTimeBetween('-30 days', 'now')->format('Y-m-d'),
            'time' => fake()->time('H:i'),
            'sentence' => "synthetic squat 3x5 80\nsynthetic plank 3x60s",
            'status' => 'pending',
            'source' => 'app',
        ];
    }

    public function parsed(): static
    {
        return $this->state(fn () => ['status' => 'parsed', 'parsed_at' => now(), 'parsed_by' => 'factory']);
    }
}
