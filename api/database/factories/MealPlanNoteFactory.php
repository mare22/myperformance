<?php

namespace Database\Factories;

use App\Models\MealPlanNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MealPlanNote> */
class MealPlanNoteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'text' => 'A synthetic note for next week.',
        ];
    }
}
