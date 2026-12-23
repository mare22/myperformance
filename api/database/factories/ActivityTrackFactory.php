<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\ActivityTrack;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A synthetic square route far from anyone's home (open ocean).
 *
 * @extends Factory<ActivityTrack>
 */
class ActivityTrackFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'activity_id' => $this->parentFor(Activity::class),
            'user_id' => $this->userOf(Activity::class, 'activity_id'),
            'source' => 'stream',
            'track' => [[0.0, -30.0], [0.01, -30.0], [0.01, -29.99], [0.0, -29.99], [0.0, -30.0]],
            'points' => 5,
            'bounds' => [-30.0, 0.0, -29.99, 0.01],
            'shape' => [0, 1000, 1000, 1000, 1000, 0, 0, 0, 0, 1000],
            'shape_points' => 5,
            'shape_breaks' => [],
            'shape_aspect' => 1.0,
            'span_m' => 1113.0,
            'computed_at' => now(),
        ];
    }
}
