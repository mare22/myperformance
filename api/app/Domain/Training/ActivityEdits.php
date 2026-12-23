<?php

declare(strict_types=1);

namespace App\Domain\Training;

use App\Domain\Garmin\GarminMapper;
use App\Domain\Import\ImportException;
use App\Domain\Import\Training\ActivityMapper;
use App\Domain\Import\Training\RawStore;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\Enums\ActivitySource;
use Illuminate\Support\Facades\DB;

/**
 * The athlete's correction of an indoor session on foot:
 * on a treadmill the watch guesses the distance from the wrist and records no
 * climb, while the treadmill's display knows both. Name, distance and climb can be corrected;
 * nothing else, and only on a session without GPS (a GPS track measured its own distance).
 *
 * Strava's values stay where they are, in the raw file; the correction lives in the edited_*
 * columns, which nothing else writes. The import re-applies it over every fresh summary
 * (overlay()), so a sync never undoes it, and a field cleared (null) takes Strava's value back
 * from the raw file. A corrected distance rescales what the watch measured with it - the stream's
 * distance and speed, the laps, the top speed - by the same factor; a corrected climb on a
 * treadmill is one steady incline, so the stream's grade becomes that incline. Kilometre splits and
 * best efforts were cut at the watch's kilometres, so they are left out of a corrected session.
 * Load then comes from heart rate (hrTSS): the watch's pace was wrong enough to need correcting,
 * and running-pace load does not fit uphill walking.
 *
 * Edits are applied in the app only; nothing is written to Strava.
 */
final class ActivityEdits
{
    /** Whether the athlete may correct this session: on foot and without a GPS track. */
    public static function editable(Activity $activity): bool
    {
        return Sports::isFoot($activity->sport_type)
            && $activity->has_gps !== true
            && ($activity->summary_polyline === null || $activity->summary_polyline === '');
    }

    /** Whether the distance or the climb the analytics read is the athlete's, not the watch's. */
    public static function corrected(Activity $activity): bool
    {
        return $activity->edited_distance_m !== null || $activity->edited_elevation_gain_m !== null;
    }

    /**
     * What the screen needs: may it be corrected, and the corrections on file (null = Strava's).
     *
     * @return array{editable: bool, name: ?string, distance_m: ?float, elevation_gain_m: ?float}
     */
    public static function view(Activity $activity): array
    {
        return [
            'editable' => self::editable($activity),
            'name' => $activity->edited_name,
            'distance_m' => $activity->edited_distance_m,
            'elevation_gain_m' => $activity->edited_elevation_gain_m,
        ];
    }

    /**
     * An activity row as the import maps it from Strava, with the athlete's corrections on top.
     *
     * @param  array<string, mixed>  $row  ActivityMapper::activity() fields (any subset)
     * @return array<string, mixed>
     */
    public static function overlay(array $row, ?Activity $activity): array
    {
        if ($activity === null) {
            return $row;
        }
        if ($activity->edited_name !== null && array_key_exists('name', $row)) {
            $row['name'] = $activity->edited_name;
        }
        if ($activity->edited_distance_m !== null && array_key_exists('distance_m', $row)) {
            $watch = (float) ($row['distance_m'] ?? 0);
            $distance = $activity->edited_distance_m;
            $moving = (int) ($row['moving_time_s'] ?? $activity->moving_time_s ?? 0);
            $row['distance_m'] = $distance;
            $row['avg_speed_mps'] = $moving > 0 ? $distance / $moving : null;
            if (array_key_exists('max_speed_mps', $row)) {
                $row['max_speed_mps'] = $watch > 0 && $row['max_speed_mps'] !== null ? $row['max_speed_mps'] * $distance / $watch : null;
            }
        }
        if ($activity->edited_elevation_gain_m !== null && array_key_exists('elevation_gain_m', $row)) {
            $row['elevation_gain_m'] = $activity->edited_elevation_gain_m;
        }

        return $row;
    }

    /**
     * The streams as the corrections say they were: distance and speed rescaled to the corrected
     * distance, and on a corrected climb the steady incline as the grade. Untouched otherwise.
     *
     * @param  array<string, mixed>|null  $streams  {type: values}
     * @return array<string, mixed>|null
     */
    public static function streams(Activity $activity, ?array $streams): ?array
    {
        if ($streams === null || ! self::corrected($activity)) {
            return $streams;
        }
        $distance = is_array($streams['distance'] ?? null) ? $streams['distance'] : null;
        $last = null;
        if ($distance !== null) {
            for ($i = count($distance) - 1; $i >= 0 && $last === null; $i--) {
                $last = is_numeric($distance[$i]) ? (float) $distance[$i] : null;
            }
        }
        if ($activity->edited_distance_m !== null && $last !== null && $last > 0) {
            $k = $activity->edited_distance_m / $last;
            foreach (['distance', 'velocity_smooth'] as $key) {
                if (is_array($streams[$key] ?? null)) {
                    $streams[$key] = array_map(fn ($v) => is_numeric($v) ? $v * $k : $v, $streams[$key]);
                }
            }
        }
        $total = $activity->distance_m;
        if ($activity->edited_elevation_gain_m !== null && $total !== null && $total > 0 && is_array($streams['time'] ?? null)) {
            $grade = round($activity->edited_elevation_gain_m / $total * 100.0, 2);
            $streams['grade_smooth'] = array_fill(0, count($streams['time']), $grade);
        }

        return $streams;
    }

    /** Lap distances (and speeds) are the watch's: the factor that takes them to the correction. */
    public static function lapFactor(Activity $activity, float $lapDistanceSum): ?float
    {
        if ($activity->edited_distance_m === null || $lapDistanceSum <= 0) {
            return null;
        }

        return $activity->edited_distance_m / $lapDistanceSum;
    }

    /**
     * PATCH /api/v1/training/activities/{activity} {name?, distance_m?, elevation_gain_m?}: a key
     * present is written (null = back to Strava's value), an absent one is left alone. The
     * session is derived again on the queue (metrics, load, the day's curve).
     *
     * @param  array<string, mixed>  $body
     */
    public static function update(Context $ctx, Activity $activity, array $body): WriteResult
    {
        if (! self::editable($activity)) {
            Input::fail('activity', 'not_editable');
        }
        $data = Input::validate(Input::decimals($body, ['distance_m', 'elevation_gain_m']), [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'distance_m' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
            'elevation_gain_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:20000'],
        ]);
        if ($data === []) {
            return new WriteResult(200, ['activity' => self::answer($activity)]);
        }

        $row = DB::transaction(function () use ($activity, $data): Activity {
            /** @var Activity $row */
            $row = Activity::query()->whereKey($activity->getKey())->lockForUpdate()->firstOrFail();
            try {
                $record = RawStore::activity($row);
            } catch (ImportException) {
                $record = null;
            }
            // the original figures, read from the raw record by its own source's mapper
            $strava = $record === null ? null : ($row->source === ActivitySource::Garmin ? (new GarminMapper)->activity($record) : ActivityMapper::activity($record));
            if ($strava === null) {
                Input::fail('activity', 'original_unavailable');
            }

            if (array_key_exists('name', $data)) {
                $name = $data['name'] === null ? '' : trim((string) $data['name']);
                $row->edited_name = $name === '' ? null : $name;
            }
            if (array_key_exists('distance_m', $data)) {
                $row->edited_distance_m = $data['distance_m'] === null ? null : round((float) $data['distance_m'], 1);
            }
            if (array_key_exists('elevation_gain_m', $data)) {
                $row->edited_elevation_gain_m = $data['elevation_gain_m'] === null ? null : round((float) $data['elevation_gain_m'], 1);
            }

            $fields = array_intersect_key($strava, array_flip(['name', 'distance_m', 'moving_time_s', 'avg_speed_mps', 'max_speed_mps', 'elevation_gain_m']));
            $row->fill(self::overlay($fields, $row));
            $edited = $row->edited_name !== null || $row->edited_distance_m !== null || $row->edited_elevation_gain_m !== null;
            $row->edited_at = $edited ? now() : null;
            if ($row->isDirty()) {
                $row->derived_at = null;
                $row->save();
            }

            return $row;
        });

        if ($row->derived_at === null) {
            DeriveQueue::dispatch((int) $row->user_id, [(int) $row->getKey()]);
        }

        return new WriteResult(200, ['activity' => self::answer($row)]);
    }

    /** @return array<string, mixed> */
    private static function answer(Activity $activity): array
    {
        return [
            'id' => (int) $activity->getKey(),
            'name' => $activity->name,
            'distance_m' => $activity->distance_m,
            'elevation_gain_m' => $activity->elevation_gain_m,
            'edit' => self::view($activity),
        ];
    }
}
