<?php

namespace Database\Factories;

use App\Models\NutritionGoal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NutritionGoal> */
class NutritionGoalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'valid_from' => '2026-01-01',
            'base_kcal' => null,
            'activity_factor' => 1.4,
            'adjustment_kcal' => 0,
            'macro_mode' => 'g_per_kg',
            'protein_g_per_kg' => 1.7,
            'fat_g_per_kg' => 0.9,
            'training_credit' => 'same_day',
            'training_credit_pct' => 1.0,
            'net_of_resting' => true,
        ];
    }
}
