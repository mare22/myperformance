<?php

namespace Database\Factories;

use App\Models\MealPlan;
use App\Models\MealPlanStaple;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MealPlanStaple> */
class MealPlanStapleFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $n = $this->next();

        return [
            'meal_plan_id' => $this->parentFor(MealPlan::class),
            'user_id' => $this->userOf(MealPlan::class, 'meal_plan_id'),
            'key' => "S{$n}",
            'name' => 'Synthetic breakfast',
            'sentence' => '200 g synthetic yoghurt, 40 g synthetic oats',
            'kcal' => fake()->numberBetween(300, 600),
            'position' => $n,
        ];
    }
}
