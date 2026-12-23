<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\BestEffort;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BestEffort> */
class BestEffortFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        [$name, $distance] = fake()->randomElement([['1k', 1000.0], ['5k', 5000.0], ['10k', 10000.0]]);
        $time = (int) round($distance / fake()->randomFloat(3, 3.0, 4.6));

        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'effort_index' => $this->next(),
            'name' => $name,
            'distance_m' => $distance,
            'elapsed_time_s' => $time,
            'moving_time_s' => $time,
            'pr_rank' => null,
        ];
    }
}
