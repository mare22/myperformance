<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A user's own synthetic food by default; shared() is a shared-catalogue row (user_id null).
 * Composition is per 100 g and roughly Atwater-consistent.
 *
 * @extends Factory<Food>
 */
class FoodFactory extends Factory
{
    public function definition(): array
    {
        $protein = fake()->randomFloat(1, 0, 30);
        $carb = fake()->randomFloat(1, 0, 70);
        $fat = fake()->randomFloat(1, 0, 30);
        $n = fake()->unique()->numberBetween(1, 1_000_000);

        return [
            'user_id' => User::factory(),
            'key' => "synthetic-food-{$n}",
            'name' => "Synthetic food {$n}",
            'kcal' => round($protein * 4 + $carb * 4 + $fat * 9, 1),
            'protein_g' => $protein,
            'carb_g' => $carb,
            'fat_g' => $fat,
            'fiber_g' => fake()->randomFloat(1, 0, 8),
            'source' => fake()->randomElement(['label', 'web', 'estimate']),
            'aliases' => [],
        ];
    }

    public function shared(): static
    {
        return $this->state(fn () => ['user_id' => null]);
    }
}
