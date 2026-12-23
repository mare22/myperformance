<?php

namespace Database\Factories;

use App\Models\Meal;
use App\Models\MealItem;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MealItem> */
class MealItemFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $grams = fake()->randomFloat(0, 30, 300);

        return [
            'meal_id' => $this->parentFor(Meal::class),
            'user_id' => $this->userOf(Meal::class, 'meal_id'),
            'position' => $this->next(),
            'name' => 'Synthetic food',
            'qty' => $grams,
            'unit' => 'g',
            'grams' => $grams,
            'kcal' => round($grams * 1.8, 1),
            'protein_g' => round($grams * 0.12, 1),
            'carb_g' => round($grams * 0.2, 1),
            'fat_g' => round($grams * 0.06, 1),
            'basis' => 'estimate',
            'confidence' => 'medium',
        ];
    }
}
