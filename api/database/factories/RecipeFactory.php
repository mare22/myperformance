<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Recipe> */
class RecipeFactory extends Factory
{
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 1_000_000);

        return [
            'user_id' => User::factory(),
            'key' => "synthetic-recipe-{$n}",
            'name' => "Synthetic recipe {$n}",
            'sentence' => "500 g synthetic food\n200 g synthetic vegetable",
            'servings' => 4.0,
            'cooked_g' => null,
            'status' => 'pending',
            'version' => 1,
        ];
    }

    public function parsed(): static
    {
        return $this->state(fn () => ['status' => 'parsed', 'parsed_at' => now(), 'parsed_by' => 'factory']);
    }
}
