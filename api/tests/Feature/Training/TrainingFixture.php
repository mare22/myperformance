<?php

namespace Tests\Feature\Training;

use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityTrack;
use App\Models\DailyLoad;
use App\Models\HrZone;
use App\Models\PaceZone;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Synthetic training data for the training API tests: nothing here comes from a real account.
 * "Today" is pinned by the tests (travelTo) to Wednesday 2026-06-17 in Europe/Belgrade, so the
 * week starts on Monday 2026-06-15.
 */
final class TrainingFixture
{
    public const TODAY = '2026-06-17';

    public const NOW_UTC = '2026-06-17 08:00:00';

    /** A signed-in-able user: 2FA confirmed, Belgrade, Monday weeks. */
    public static function user(array $attributes = []): User
    {
        return User::factory()->withTwoFactor()->create($attributes + ['timezone' => 'Europe/Belgrade', 'week_start' => 'monday']);
    }

    /**
     * An outdoor run with a metrics row, figures pinned (no randomness in what tests assert).
     *
     * @param  array<string, mixed>  $activity
     * @param  array<string, mixed>|null  $metrics  null = no metrics row (not derived)
     */
    public static function run(User $user, string $date, array $activity = [], ?array $metrics = []): Activity
    {
        $a = Activity::factory()->for($user)->on($date)->create($activity + [
            'name' => 'Synthetic run',
            'sport_type' => 'Run',
            'distance_m' => 10000.0,
            'moving_time_s' => 3000,
            'elapsed_time_s' => 3100,
            'elevation_gain_m' => 100.0,
            'elev_high_m' => 250.0,
            'elev_low_m' => 150.0,
            'avg_hr' => 145.0,
            'max_hr' => 170.0,
            'workout_type' => null,
            'summary_polyline' => 'abc',
            'derived_at' => now(),
            'detail_synced_at' => now(),
            'streams_synced_at' => now(),
        ]);
        if ($metrics !== null) {
            ActivityMetric::factory()->for($a)->create($metrics + [
                'gap_avg_speed_mps' => 3.4, 'gap_distance_m' => 10200.0, 'decoupling_pct' => 3.0,
                'efficiency_factor' => 0.0234, 'intensity_factor' => 0.8, 'load' => 60.0, 'load_source' => 'hrtss',
                'hrtss' => 60.0, 'elevation_loss_m' => 95.0, 'vam_m_per_h' => 400.0, 'moving_sample_s' => 3000.0,
            ]);
        }

        return $a;
    }

    /** A gym session: no distance, no climb, no GPS (null, never 0). */
    public static function gym(User $user, string $date, array $activity = [], ?array $metrics = []): Activity
    {
        $a = Activity::factory()->for($user)->gym()->on($date)->create($activity + [
            'moving_time_s' => 3600, 'elapsed_time_s' => 3700, 'avg_hr' => 110.0, 'max_hr' => 140.0,
            'summary_polyline' => null, 'derived_at' => now(), 'elev_high_m' => null, 'elev_low_m' => null,
        ]);
        if ($metrics !== null) {
            ActivityMetric::factory()->for($a)->create($metrics + [
                'gap_avg_speed_mps' => null, 'gap_distance_m' => null, 'decoupling_pct' => null, 'efficiency_factor' => null,
                'intensity_factor' => null, 'load' => 45.0, 'load_source' => 'duration', 'hrtss' => null,
                'elevation_loss_m' => null, 'vam_m_per_h' => null, 'moving_sample_s' => 3600.0,
            ]);
        }

        return $a;
    }

    /** A treadmill run: distance yes, climb not measured (trainer), no GPS. */
    public static function treadmill(User $user, string $date, array $activity = []): Activity
    {
        return self::run($user, $date, $activity + [
            'name' => 'Synthetic treadmill', 'trainer' => true, 'elevation_gain_m' => 0.0,
            'elev_high_m' => 0.0, 'elev_low_m' => 0.0, 'summary_polyline' => null,
        ], ['elevation_loss_m' => 30.0, 'vam_m_per_h' => 10.0]);
    }

    /** A track row for the card shape and the map. */
    public static function track(Activity $activity): ActivityTrack
    {
        return ActivityTrack::factory()->for($activity)->create();
    }

    /** Five HR zones valid from a date, with an explicit lower bound for zone 2 (index 1). */
    public static function hrZones(User $user, string $validFrom, int $z2Lo = 130): void
    {
        $bounds = [[0, 120], [$z2Lo, 150], [150, 165], [165, 178], [178, null]];
        $bounds[0][1] = $z2Lo;
        foreach ($bounds as $i => [$lo, $hi]) {
            HrZone::factory()->for($user)->create(['valid_from' => $validFrom, 'zone_index' => $i, 'name' => 'Z'.($i + 1),
                'min_bpm' => $lo, 'max_bpm' => $hi]);
        }
    }

    public static function paceZones(User $user, string $validFrom): void
    {
        $bounds = [[360, null], [300, 360], [270, 300], [240, 270], [null, 240]];
        foreach ($bounds as $i => [$fast, $slow]) {
            PaceZone::factory()->for($user)->create(['valid_from' => $validFrom, 'zone_index' => $i, 'name' => 'P'.($i + 1),
                'fast_s_per_km' => $fast, 'slow_s_per_km' => $slow]);
        }
    }

    /**
     * One daily_loads row per day from $start to $end with the given load and simple curves.
     */
    public static function dailyLoads(User $user, string $start, string $end, float $load = 50.0): void
    {
        $day = CarbonImmutable::parse($start);
        $ctl = 30.0;
        $atl = 30.0;
        while ($day->format('Y-m-d') <= $end) {
            $tsb = round($ctl - $atl, 1);
            $ctl += ($load - $ctl) / 42;
            $atl += ($load - $atl) / 7;
            DailyLoad::factory()->for($user)->create([
                'local_date' => $day->format('Y-m-d'), 'load' => $load, 'activity_count' => 1, 'unloaded_count' => 0,
                'ctl' => round($ctl, 1), 'atl' => round($atl, 1), 'tsb' => $tsb, 'acwr' => 1.0, 'ramp_pct' => 0.0,
                'monotony' => null, 'strain' => null, 'computed_at' => now(),
            ]);
            $day = $day->addDay();
        }
    }
}
