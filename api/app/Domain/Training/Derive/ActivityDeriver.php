<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use App\Domain\Import\Training\RawStore;
use App\Domain\Training\ActivityEdits;
use App\Domain\Training\Analytics\ActivityMetrics;
use App\Domain\Training\Analytics\Route;
use App\Domain\Training\Analytics\Streams;
use App\Domain\Training\Analytics\StreamSet;
use App\Domain\Training\Analytics\TrainingProfile;
use App\Models\Activity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Everything derived from one activity's raw files:
 * the activity_metrics row, its activity_zone_times rows
 * (hr, and gap or pace for runs), the activity_tracks row (map track and card shape), and
 * activities.derived_at. Pure function of the raw store and the profile, so running it twice
 * writes the same numbers.
 *
 * The streams file is read once; an activity without one still gets a metrics row (a load from
 * duration where the sport allows it) and a track row (from Strava's summary polyline, or a row
 * of nulls with 0 points, so --only-missing does not reconsider it every time).
 *
 * Writes are upserts, scoped explicitly by the activity's user_id, inside one transaction. That
 * transaction first checks, under the profile's lock, that the profile the numbers were computed
 * from is still the one in force for the activity: a profile saved while the derive was
 * computing has marked the activity for a new derive, and a result from the profile before it
 * must not take that mark away. Such a result is dropped and the activity computed again from
 * the profile in force, ATTEMPTS times at most (then ProfileChanged).
 */
final class ActivityDeriver
{
    /**
     * Bump when a formula changes: mp:derive --only-missing recomputes every activity whose
     * metrics carry an older version.
     */
    public const FORMULA_VERSION = 2; // 2: no GAP, NGP, decoupling or EF off foot

    /** How many times one derive computes an activity whose profile keeps changing under it. */
    public const ATTEMPTS = 3;

    /** metric key from ActivityMetrics::derive() => activity_metrics column */
    public const COLUMNS = [
        'elevation_loss_m' => 'elevation_loss_m',
        'elevation_gain_m_computed' => 'elevation_gain_computed_m',
        'gap_average_speed' => 'gap_avg_speed_mps',
        'gap_distance_m' => 'gap_distance_m',
        'normalized_grade_pct' => 'normalized_grade_pct',
        'vam_m_per_h' => 'vam_m_per_h',
        'decoupling_pct' => 'decoupling_pct',
        'efficiency_factor' => 'efficiency_factor',
        'hr_reserve_avg_pct' => 'hr_reserve_avg_pct',
        'hrtss' => 'hrtss',
        'trimp' => 'trimp',
        'rtss' => 'rtss',
        'intensity_factor' => 'intensity_factor',
        'load' => 'load',
        'load_source' => 'load_source',
        'hr_sample_seconds' => 'hr_sample_s',
        'moving_sample_seconds' => 'moving_sample_s',
    ];

    /**
     * Compute and store every derived row of one activity. `$profile` is the profile in force
     * for it as the caller read it; when another one is in force by the time the result is
     * stored, the activity is computed again from that one.
     *
     * @return array{metrics: array<string, mixed>, zone_rows: int, has_streams: bool, has_hr_zones: bool, track_source: ?string}
     *
     * @throws ProfileChanged when the profile changed during every attempt: nothing is stored
     *                        and the activity stays marked, for the next derive of what is missing
     */
    public function derive(Activity $activity, TrainingProfile $profile, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        // a corrected indoor session (ActivityEdits): the streams rescaled to the athlete's
        // distance and climb, and its load from heart rate, never from the watch's pace
        $streams = ActivityEdits::streams($activity, RawStore::streams($activity));

        $latlng = is_array($streams) ? ($streams['latlng'] ?? null) : null;
        $track = Route::track(is_array($latlng) ? $latlng : null, $activity->summary_polyline);

        for ($attempt = 1; ; $attempt++) {
            $derived = ActivityMetrics::derive(
                $streams,
                (string) $activity->sport_type,
                $activity->distance_m,
                $activity->moving_time_s,
                $profile,
                paceLoad: ! ActivityEdits::corrected($activity),
            );
            $metrics = $derived['metrics'];

            // NGP is the rTSS input; stored wherever GAP is.
            $ngp = null;
            if ($metrics['gap_average_speed'] !== null) {
                $set = StreamSet::build($streams);
                $ngp = $set === null ? null : Streams::normalizedGradedSpeed($set);
            }

            $inForce = $this->store($activity, $profile, $metrics, $ngp, $derived['zone_time'], $track, $now);
            if ($inForce === null) {
                break;
            }
            if ($attempt === self::ATTEMPTS) {
                throw new ProfileChanged("Activity {$activity->getKey()} was not derived: its profile changed during each of ".self::ATTEMPTS.' attempts.');
            }
            $profile = $inForce;
        }

        $hasHrZones = false;
        foreach ($derived['zone_time'] as $row) {
            $hasHrZones = $hasHrZones || $row['model'] === 'hr';
        }

        return [
            'metrics' => $metrics,
            'zone_rows' => count($derived['zone_time']),
            'has_streams' => $metrics['moving_sample_seconds'] !== null,
            'has_hr_zones' => $hasHrZones,
            'track_source' => $track['source'],
        ];
    }

    /**
     * Store what was computed from `$profile`, unless another profile is in force by now.
     *
     * @param  array<string, mixed>  $metrics
     * @param  list<array{model: string, zone_index: int, zone_name: string, seconds: float}>  $zoneTime
     * @param  array<string, mixed>  $track
     * @return TrainingProfile|null null when the rows were written; otherwise nothing was
     *                              written and this is the profile now in force for the activity
     */
    private function store(Activity $activity, TrainingProfile $profile, array $metrics, ?float $ngp, array $zoneTime, array $track, CarbonImmutable $now): ?TrainingProfile
    {
        $activityId = (int) $activity->getKey();
        $userId = (int) $activity->user_id;
        $stamp = $now->toIso8601String();

        $row = ['user_id' => $userId, 'activity_id' => $activityId];
        foreach (self::COLUMNS as $key => $column) {
            $row[$column] = self::finite($metrics[$key]);
        }
        $row['ngp_speed_mps'] = self::finite($ngp);
        $row['formula_version'] = self::FORMULA_VERSION;
        $row['computed_at'] = $stamp;
        $row['created_at'] = $stamp;
        $row['updated_at'] = $stamp;

        $zones = [];
        foreach ($zoneTime as $z) {
            $zones[] = [
                'user_id' => $userId,
                'activity_id' => $activityId,
                'model' => $z['model'],
                'zone_index' => $z['zone_index'],
                'zone_name' => mb_substr($z['zone_name'], 0, 16),
                'seconds' => $z['seconds'],
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        $trackRow = [
            'user_id' => $userId,
            'activity_id' => $activityId,
            'source' => $track['source'],
            'track' => self::json($track['track']),
            'points' => $track['points'],
            'bounds' => self::json($track['bounds']),
            'shape' => self::json($track['shape']),
            'shape_points' => $track['shape_pts'],
            'shape_breaks' => self::json($track['shape_breaks']),
            'shape_aspect' => $track['shape_aspect'],
            'span_m' => $track['span_m'],
            'computed_at' => $stamp,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];

        $localDate = $activity->local_date->format('Y-m-d');

        return DB::transaction(function () use ($activityId, $userId, $localDate, $profile, $row, $zones, $trackRow, $stamp): ?TrainingProfile {
            // A writer of the profile holds this lock until it commits, so what is read under it
            // stays in force until this transaction ends: the stamp below can only confirm a
            // result from the profile the writers' marks already account for.
            TrainingProfiles::lock($userId, shared: true);
            $inForce = TrainingProfiles::for($userId)->on($localDate);
            if (serialize($inForce) !== serialize($profile)) {
                return $inForce;
            }

            DB::table('activity_metrics')->upsert(
                [$row], ['activity_id'], array_values(array_diff(array_keys($row), ['user_id', 'activity_id', 'created_at'])),
            );

            // Replace the set (a model or zone may have gone); the upsert, not an insert, so a
            // derive of the same activity running alongside cannot trip the unique key.
            DB::table('activity_zone_times')->where('user_id', $userId)->where('activity_id', $activityId)->delete();
            if ($zones !== []) {
                DB::table('activity_zone_times')->upsert(
                    $zones, ['activity_id', 'model', 'zone_index'], ['zone_name', 'seconds', 'updated_at'],
                );
            }

            DB::table('activity_tracks')->upsert(
                [$trackRow], ['activity_id'], array_values(array_diff(array_keys($trackRow), ['user_id', 'activity_id', 'created_at'])),
            );

            DB::table('activities')->where('user_id', $userId)->where('id', $activityId)
                ->update(['derived_at' => $stamp]);

            return null;
        });
    }

    /** NaN or infinity never reaches the database: it is a missing number. */
    private static function finite(mixed $value): mixed
    {
        return is_float($value) && ! is_finite($value) ? null : $value;
    }

    private static function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
