<?php

namespace Database\Factories;

use App\Models\MealPlan;
use App\Models\MealPlanCooking;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MealPlanCooking> */
class MealPlanCookingFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $n = $this->next();

        return [
            'meal_plan_id' => $this->parentFor(MealPlan::class),
            'user_id' => $this->userOf(MealPlan::class, 'meal_plan_id'),
            'key' => "pot-{$n}",
            'name' => 'Synthetic stew',
            'local_date' => $this->columnOf(MealPlan::class, 'meal_plan_id', 'week_start'),
            'servings' => 4.0,
            'fridge_days' => 3,
            'labels' => [],
            'position' => $n,
        ];
    }
}
