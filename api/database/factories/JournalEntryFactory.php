<?php

namespace Database\Factories;

use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<JournalEntry> */
class JournalEntryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'local_date' => fake()->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
            'type' => 'note',
            'label' => 'Synthetic note',
            'note' => 'Synthetic text.',
        ];
    }

    public function injury(): static
    {
        return $this->state(fn () => [
            'type' => 'injury', 'area' => 'calf', 'label' => 'Synthetic niggle', 'severity' => 2, 'affects_running' => true,
        ]);
    }

    public function illness(): static
    {
        return $this->state(fn () => ['type' => 'illness', 'label' => 'Synthetic cold']);
    }

    public function weight(): static
    {
        return $this->state(fn () => ['type' => 'weight', 'label' => null, 'note' => null, 'value' => fake()->randomFloat(1, 60, 85)]);
    }
}
