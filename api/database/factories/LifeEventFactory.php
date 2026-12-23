<?php

namespace Database\Factories;

use App\Models\LifeEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LifeEvent> */
class LifeEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'local_date' => fake()->dateTimeBetween('now', '+4 months')->format('Y-m-d'),
            'end_date' => null,
            'title' => 'Synthetic event',
            'kind' => 'event',
            'note' => null,
        ];
    }
}
