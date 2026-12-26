<?php

namespace Database\Factories;

use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** A free-form planned meal on the plan's first day. @extends Factory<MealPlanEntry> */
class MealPlanEntryFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $slot = fake()->randomElement(['breakfast', 'lunch', 'snack', 'dinner']);
        $n = $this->next() + 1;

        return [
            'meal_plan_id' => $this->parentFor(MealPlan::class),
            'user_id' => $this->userOf(MealPlan::class, 'meal_plan_id'),
            'local_date' => $this->columnOf(MealPlan::class, 'meal_plan_id', 'week_start'),
            'slot' => $slot,
            'n' => $n,
            'entry_key' => fn (array $a) => MealPlanEntry::keyFor(substr((string) $a['local_date'], 0, 10), $slot, $n),
            'title' => 'Synthetic dish',
            'source_kind' => 'free',
            'kcal' => fake()->numberBetween(300, 900),
            'servings' => 1.0,
        ];
    }
}
