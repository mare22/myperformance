<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * A synthetic outdoor run by default; gym() and treadmill() give the shapes where Strava's 0.0
 * distance/elevation is stored as null.
 *
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    public const TIMEZONE = 'Europe/Belgrade';

    public function definition(): array
    {
        $utc = Carbon::instance(fake()->dateTimeBetween('-1 year', '-1 day', 'UTC'))->utc();
        $local = $utc->copy()->setTimezone(self::TIMEZONE);
        $distance = fake()->randomFloat(1, 3000, 25000);
        $speed = fake()->randomFloat(3, 2.5, 4.5);
        $moving = (int) round($distance / $speed);
        $hr = fake()->randomFloat(1, 125, 165);

        return [
            'user_id' => User::factory(),
            'strava_id' => fake()->unique()->numberBetween(10_000_000_000, 19_999_999_999),
            'source' => 'strava',
            'name' => 'Synthetic run',
            'sport_type' => 'Run',
            'workout_type' => null,
            'start_utc' => $utc,
            'start_local' => $local->format('Y-m-d H:i:s'),
            'local_date' => $local->toDateString(),
            'timezone' => self::TIMEZONE,
            'utc_offset_s' => $local->getOffset(),
            'distance_m' => $distance,
            'moving_time_s' => $moving,
            'elapsed_time_s' => $moving + fake()->numberBetween(0, 300),
            'elevation_gain_m' => fake()->randomFloat(1, 0, 400),
            'avg_speed_mps' => $speed,
            'max_speed_mps' => round($speed * 1.4, 3),
            'avg_hr' => $hr,
            'max_hr' => round($hr + fake()->randomFloat(1, 10, 25), 1),
            'has_heartrate' => true,
            'avg_cadence' => fake()->randomFloat(1, 80, 92),
            'calories' => round($distance / 1000 * 65),
            'has_gps' => true,
            'trainer' => false,
            'commute' => false,
            'manual' => false,
            'raw_path' => fn (array $a) => "activities/{$a['strava_id']}.json",
            'summary_synced_at' => now(),
        ];
    }

    /** A gym session: no distance, pace or elevation - null, never 0. */
    public function gym(): static
    {
        return $this->state(fn () => [
            'name' => 'Synthetic gym session',
            'sport_type' => 'WeightTraining',
            'distance_m' => null,
            'elevation_gain_m' => null,
            'avg_speed_mps' => null,
            'max_speed_mps' => null,
            'avg_cadence' => null,
            'has_gps' => false,
        ]);
    }

    /** A treadmill run: distance yes, elevation missing, no GPS. */
    public function treadmill(): static
    {
        return $this->state(fn () => [
            'trainer' => true,
            'elevation_gain_m' => null,
            'has_gps' => false,
        ]);
    }

    public function race(): static
    {
        return $this->state(fn () => ['workout_type' => Activity::WORKOUT_RACE]);
    }

    public function on(string $localDate): static
    {
        return $this->state(function () use ($localDate) {
            $local = Carbon::parse($localDate.' 07:30:00', self::TIMEZONE);

            return [
                'start_utc' => $local->copy()->utc(),
                'start_local' => $local->format('Y-m-d H:i:s'),
                'local_date' => $localDate,
                'utc_offset_s' => $local->getOffset(),
            ];
        });
    }
}
