<?php

namespace Database\Factories;

use App\Models\MealPlanWish;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MealPlanWish> */
class MealPlanWishFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'text' => 'Synthetic dish',
            'servings' => 2.0,
        ];
    }
}
