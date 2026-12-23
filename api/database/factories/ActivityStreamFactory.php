<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\ActivityStream;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ActivityStream> */
class ActivityStreamFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'path' => fn (array $a) => "streams/{$a['activity_id']}.json.gz",
            'keys' => ['time', 'distance', 'heartrate', 'altitude', 'latlng', 'velocity_smooth', 'grade_smooth', 'moving'],
            'sample_count' => fake()->numberBetween(600, 9000),
            'is_empty' => false,
            'fetched_at' => now(),
        ];
    }
}
