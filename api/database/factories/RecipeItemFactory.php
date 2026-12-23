<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\RecipeItem;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecipeItem> */
class RecipeItemFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $grams = fake()->randomFloat(0, 50, 500);

        return [
            'recipe_id' => $this->parentFor(Recipe::class),
            'user_id' => $this->userOf(Recipe::class, 'recipe_id'),
            'position' => $this->next(),
            'line' => "{$grams} g synthetic food",
            'name' => 'Synthetic food',
            'qty' => $grams,
            'unit' => 'g',
            'grams' => $grams,
            'kcal' => round($grams * 1.5, 1),
            'protein_g' => round($grams * 0.1, 1),
            'carb_g' => round($grams * 0.2, 1),
            'fat_g' => round($grams * 0.03, 1),
            'basis' => 'estimate',
            'confidence' => 'medium',
        ];
    }
}
