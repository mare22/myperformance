<?php

namespace Database\Factories;

use App\Models\MealPlan;
use App\Models\User;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/** @extends Factory<MealPlan> */
class MealPlanFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $start = Carbon::today()->startOfWeek()->subWeeks($this->next());

        return [
            'user_id' => User::factory(),
            'week_start' => $start->toDateString(),
            'week_end' => $start->copy()->addDays(6)->toDateString(),
            'title' => 'Synthetic week',
            'lede' => 'A synthetic purpose line.',
            'status' => 'active',
            'days' => [$start->toDateString() => 'office'],
            'sections' => [['title' => null, 'md' => 'Synthetic prose.']],
        ];
    }
}
