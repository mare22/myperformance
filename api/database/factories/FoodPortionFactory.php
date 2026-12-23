<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\FoodPortion;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A portion owned like its food (shared food -> shared portion). A user's own portion on a shared
 * food: ->for($sharedFood)->state(['user_id' => $user->id]).
 *
 * @extends Factory<FoodPortion>
 */
class FoodPortionFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'food_id' => $this->parentFor(Food::class),
            'user_id' => $this->userOf(Food::class, 'food_id'),
            'unit' => 'unit-'.$this->next(),
            'grams' => fake()->randomFloat(1, 5, 250),
            'source' => 'estimate',
        ];
    }
}
