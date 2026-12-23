<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\FoodFavourite;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A star on one of the user's own synthetic foods (a new food for that user by default).
 *
 * @extends Factory<FoodFavourite>
 */
class FoodFavouriteFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'food_id' => $this->parentFor(Food::class),
            'user_id' => $this->userOf(Food::class, 'food_id'),
        ];
    }
}
