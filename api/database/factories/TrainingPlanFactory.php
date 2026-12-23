<?php

namespace Database\Factories;

use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/** @extends Factory<TrainingPlan> */
class TrainingPlanFactory extends Factory
{
    public function definition(): array
    {
        $start = Carbon::today()->startOfWeek();

        return [
            'user_id' => User::factory(),
            'slug' => 'synthetic-block-'.fake()->unique()->numberBetween(1, 1_000_000),
            'title' => 'Synthetic block',
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addWeeks(4)->subDay()->toDateString(),
            'status' => 'active',
            'plan_format' => 2,
            'sections' => [['title' => 'Goal', 'level' => 2, 'md' => 'Synthetic goal.']],
        ];
    }
}
