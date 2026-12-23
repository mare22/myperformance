<?php

namespace Database\Factories;

use App\Models\AthleteProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic physiology only.
 *
 * @extends Factory<AthleteProfile>
 */
class AthleteProfileFactory extends Factory
{
    public function definition(): array
    {
        $max = fake()->numberBetween(178, 198);

        return [
            'user_id' => User::factory(),
            'birthdate' => fake()->dateTimeBetween('-55 years', '-20 years')->format('Y-m-d'),
            'birth_year' => null,
            'sex' => fake()->randomElement(['M', 'F']),
            'height_cm' => fake()->randomFloat(1, 160, 195),
            'weight_kg' => fake()->randomFloat(1, 55, 90),
            'max_hr' => $max,
            'resting_hr' => fake()->numberBetween(42, 60),
            'lthr' => $max - fake()->numberBetween(12, 20),
            'hr_basis' => 'explicit',
            'threshold_pace_s_per_km' => fake()->randomFloat(1, 230, 330),
            'pace_basis' => 'threshold_speed',
            'pace_use_gap' => true,
        ];
    }
}
