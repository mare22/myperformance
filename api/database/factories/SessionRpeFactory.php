<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\SessionRpe;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SessionRpe> */
class SessionRpeFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'local_date' => $this->columnOf(Activity::class, 'activity_id', 'local_date'),
            'rpe' => fake()->numberBetween(2, 9),
            'note' => null,
        ];
    }
}
