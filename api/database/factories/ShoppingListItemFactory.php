<?php

namespace Database\Factories;

use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A free-standing item; create(['meal_plan_id' => ...]) ties it to a plan's week. @extends Factory<ShoppingListItem> */
class ShoppingListItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Synthetic groceries',
            'quantity' => fake()->randomFloat(1, 1, 5),
            'unit' => 'kg',
            'source' => 'manual',
        ];
    }
}
