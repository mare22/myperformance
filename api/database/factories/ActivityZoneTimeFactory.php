<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\ActivityZoneTime;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ActivityZoneTime> */
class ActivityZoneTimeFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $n = $this->next();

        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'model' => ['hr', 'pace', 'gap'][intdiv($n, 5) % 3],
            'zone_index' => $n,
            'zone_name' => 'Z'.($n % 5 + 1),
            'seconds' => fake()->randomFloat(1, 0, 3600),
        ];
    }
}
