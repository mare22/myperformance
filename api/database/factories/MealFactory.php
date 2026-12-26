<?php

namespace Database\Factories;

use App\Models\Meal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A pending synthetic meal (no items yet: unknown, not zero). parsed() marks it costed. @extends Factory<Meal> */
class MealFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'local_date' => fake()->dateTimeBetween('-30 days', 'now')->format('Y-m-d'),
            'time' => fake()->time('H:i'),
            'slot' => fake()->randomElement(['breakfast', 'lunch', 'snack', 'dinner', null]),
            'sentence' => '2 synthetic eggs, 1 slice of synthetic bread',
            'status' => 'pending',
            'source' => 'app',
        ];
    }

    public function parsed(): static
    {
        return $this->state(fn () => ['status' => 'parsed', 'parsed_at' => now(), 'parsed_by' => 'factory']);
    }
}
