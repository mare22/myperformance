<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Strava\StravaId;
use App\Models\Activity;
use Carbon\CarbonImmutable;

/**
 * A cached Strava record ({summary, detail, fetched}, one
 * raw/activities/<id>.json) into the rows of activities, laps, splits and best_efforts. Pure: no
 * database, no clock. The rules for what a stored zero means are applied once, here:
 *
 * - Distance: Strava's 0.0 is "measured nothing" on every sport (gym, treadmill without a
 *   footpod, a manual entry), never a run of no length - null. The
 *   average and top speed of an activity without a distance are null for the same reason.
 * - Climb: above zero is a climb; a zero is a flat session only on foot, outdoors (not trainer,
 *   not manual) and with an altitude to take it from - otherwise null.
 * - Altitude: the 0/0 elev_high/elev_low pair Strava stores for "no altitude" is null.
 * - sport_type is Strava's, verbatim; workout_type null stays null (Strava's default) and 0
 *   stays 0.
 * - start_local and local_date are the activity's own wall clock (start_date_local), whatever
 *   zone the user lives in now.
 */
final class ActivityMapper
{
    /**
     * The summary overlaid with the detail's non-null fields (the detail is the richer, later
     * fetch; a null there never erases a summary value).
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function source(array $record): array
    {
        $summary = is_array($record['summary'] ?? null) ? $record['summary'] : [];
        $detail = is_array($record['detail'] ?? null) ? $record['detail'] : [];

        return array_replace($summary, array_filter($detail, fn ($v) => $v !== null));
    }

    /**
     * The activities row, or null when the record has no id or start time.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>|null
     */
    public static function activity(array $record): ?array
    {
        $src = self::source($record);
        $stravaId = StravaId::of($src);
        if ($stravaId === null || empty($src['start_date_local']) || empty($src['start_date'])) {
            return null;
        }

        $startLocal = self::wallClock($src['start_date_local']);
        if ($startLocal === null) {
            return null;
        }
        $sport = self::str($src['sport_type'] ?? null) ?? self::str($src['type'] ?? null) ?? 'Unknown';
        $fetched = is_array($record['fetched'] ?? null) ? $record['fetched'] : [];
        $hasDetail = ! empty($record['detail']);
        $polyline = self::str(($src['map'] ?? [])['summary_polyline'] ?? null);
        $distance = self::positive($src['distance'] ?? null);
        [$high, $low] = self::altitude($src['elev_high'] ?? null, $src['elev_low'] ?? null);

        return [
            'strava_id' => $stravaId,
            'source' => 'strava',
            'name' => self::text($src['name'] ?? null),
            'description' => self::text($src['description'] ?? null),
            'sport_type' => $sport,
            'workout_type' => self::int($src['workout_type'] ?? null),
            'start_utc' => CarbonImmutable::parse((string) $src['start_date'])->utc(),
            'start_local' => $startLocal,
            'local_date' => substr($startLocal, 0, 10),
            'timezone' => self::ianaTimezone($src['timezone'] ?? null),
            'utc_offset_s' => self::int($src['utc_offset'] ?? null),
            'distance_m' => $distance,
            'moving_time_s' => self::int($src['moving_time'] ?? null),
            'elapsed_time_s' => self::int($src['elapsed_time'] ?? null),
            'elevation_gain_m' => self::climb($sport, $src),
            'elev_high_m' => $high,
            'elev_low_m' => $low,
            'avg_speed_mps' => $distance === null ? null : self::float($src['average_speed'] ?? null),
            'max_speed_mps' => $distance === null ? null : self::float($src['max_speed'] ?? null),
            'avg_hr' => self::float($src['average_heartrate'] ?? null),
            'max_hr' => self::float($src['max_heartrate'] ?? null),
            'has_heartrate' => self::bool($src['has_heartrate'] ?? null),
            'avg_cadence' => self::float($src['average_cadence'] ?? null),
            'avg_watts' => self::float($src['average_watts'] ?? null),
            'weighted_avg_watts' => self::float($src['weighted_average_watts'] ?? null),
            'device_watts' => self::bool($src['device_watts'] ?? null),
            'kilojoules' => self::float($src['kilojoules'] ?? null),
            'calories' => self::float($src['calories'] ?? null),
            'suffer_score' => self::float($src['suffer_score'] ?? null),
            'perceived_exertion' => self::float($src['perceived_exertion'] ?? null),
            'has_gps' => $polyline !== null || (is_array($src['start_latlng'] ?? null) && count($src['start_latlng']) === 2),
            'trainer' => self::bool($src['trainer'] ?? null),
            'commute' => self::bool($src['commute'] ?? null),
            'manual' => self::bool($src['manual'] ?? null),
            'is_private' => self::bool($src['private'] ?? null),
            'visibility' => self::str($src['visibility'] ?? null),
            'device_name' => self::str($src['device_name'] ?? null),
            'external_id' => self::str($src['external_id'] ?? null),
            'upload_id' => self::int($src['upload_id'] ?? null) ?: null,
            'pr_count' => self::int($src['pr_count'] ?? null),
            'achievement_count' => self::int($src['achievement_count'] ?? null),
            'summary_polyline' => $polyline,
            'summary_synced_at' => self::instant($fetched['summary'] ?? null),
            'detail_synced_at' => $hasDetail ? self::instant($fetched['detail'] ?? null) : null,
        ];
    }

    /**
     * Laps keyed by lap_index (Strava's, else the 1-based position; a repeated index keeps the
     * last). On an activity without a distance a lap's 0 m is not a
     * measurement either; on one with a distance a 0 m lap is a real standing rest and stays.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $activity  the row from activity()
     * @return array<int, array<string, mixed>>
     */
    public static function laps(array $record, array $activity): array
    {
        $measured = $activity['distance_m'] !== null;
        $climbs = $activity['elevation_gain_m'] !== null;
        $rows = [];

        foreach (self::list($record, 'laps') as $i => $lap) {
            $index = self::int($lap['lap_index'] ?? null) ?: $i + 1;
            $distance = self::float($lap['distance'] ?? null);
            $gain = self::float($lap['total_elevation_gain'] ?? null);
            $rows[$index] = [
                'strava_lap_id' => self::int($lap['id'] ?? null),
                'name' => self::str($lap['name'] ?? null),
                'split' => self::int($lap['split'] ?? null),
                'start_local' => self::wallClock($lap['start_date_local'] ?? null),
                'distance_m' => $measured ? $distance : self::positive($distance),
                'elapsed_time_s' => self::int($lap['elapsed_time'] ?? null),
                'moving_time_s' => self::int($lap['moving_time'] ?? null),
                'avg_speed_mps' => $measured ? self::float($lap['average_speed'] ?? null) : null,
                'max_speed_mps' => $measured ? self::float($lap['max_speed'] ?? null) : null,
                'avg_hr' => self::float($lap['average_heartrate'] ?? null),
                'max_hr' => self::float($lap['max_heartrate'] ?? null),
                'avg_cadence' => self::float($lap['average_cadence'] ?? null),
                'avg_watts' => self::float($lap['average_watts'] ?? null),
                'elevation_gain_m' => $climbs ? $gain : self::positive($gain),
                'start_index' => self::int($lap['start_index'] ?? null),
                'end_index' => self::int($lap['end_index'] ?? null),
                'pace_zone' => self::int($lap['pace_zone'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * Per-kilometre splits (splits_metric) keyed by split_index (Strava's "split", else the
     * 1-based position).
     *
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    public static function splits(array $record): array
    {
        $rows = [];
        foreach (self::list($record, 'splits_metric') as $i => $split) {
            $index = self::int($split['split'] ?? null) ?: $i + 1;
            $rows[$index] = [
                'distance_m' => self::float($split['distance'] ?? null),
                'elapsed_time_s' => self::int($split['elapsed_time'] ?? null),
                'moving_time_s' => self::int($split['moving_time'] ?? null),
                'elevation_difference_m' => self::float($split['elevation_difference'] ?? null),
                'avg_speed_mps' => self::float($split['average_speed'] ?? null),
                'avg_gap_speed_mps' => self::float($split['average_grade_adjusted_speed'] ?? null),
                'avg_hr' => self::float($split['average_heartrate'] ?? null),
                'pace_zone' => self::int($split['pace_zone'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * Best efforts keyed by their 1-based position. Only enriched
     * (detail-fetched) runs have them.
     *
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    public static function bestEfforts(array $record): array
    {
        $rows = [];
        foreach (self::list($record, 'best_efforts') as $i => $effort) {
            $name = self::str($effort['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $rows[$i + 1] = [
                'strava_effort_id' => self::int($effort['id'] ?? null),
                'name' => mb_substr($name, 0, 64),
                'distance_m' => self::float($effort['distance'] ?? null),
                'elapsed_time_s' => self::int($effort['elapsed_time'] ?? null),
                'moving_time_s' => self::int($effort['moving_time'] ?? null),
                'pr_rank' => self::int($effort['pr_rank'] ?? null),
                'start_index' => self::int($effort['start_index'] ?? null),
                'end_index' => self::int($effort['end_index'] ?? null),
                'start_local' => self::wallClock($effort['start_date_local'] ?? null),
            ];
        }

        return $rows;
    }

    /** Strava sends "(GMT+01:00) Europe/Belgrade"; keep the IANA part. */
    public static function ianaTimezone(mixed $raw): ?string
    {
        $raw = self::str($raw);
        if ($raw === null) {
            return null;
        }
        $pos = strrpos($raw, ') ');

        return trim($pos === false ? $raw : substr($raw, $pos + 2)) ?: null;
    }

    /**
     * Metres of climb as a measurement, else null.
     *
     * @param  array<string, mixed>  $src
     */
    public static function climb(string $sport, array $src): ?float
    {
        $gain = self::float($src['total_elevation_gain'] ?? null);
        if ($gain === null) {
            return null;
        }
        if ($gain > 0) {
            return $gain;
        }
        if (! in_array($sport, Activity::FOOT, true) || ! empty($src['trainer']) || ! empty($src['manual'])) {
            return null;
        }
        $high = self::float($src['elev_high'] ?? null);
        if ($high === null || ($high == 0 && empty($src['elev_low']))) {
            return null;
        }

        return 0.0;
    }

    /**
     * The 0/0 pair Strava stores when the device had no altitude reads as absent.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private static function altitude(mixed $high, mixed $low): array
    {
        $high = self::float($high);
        $low = self::float($low);

        return $high === null || ($high == 0 && ! $low) ? [null, null] : [$high, $low];
    }

    /** "2026-10-01T07:15:00Z" (Strava's local time, falsely marked Z) -> "2026-10-01 07:15:00". */
    private static function wallClock(mixed $value): ?string
    {
        $value = self::str($value);
        if ($value === null || ! preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/', $value, $m)) {
            return null;
        }

        return "{$m[1]} {$m[2]}";
    }

    private static function instant(mixed $value): ?CarbonImmutable
    {
        $value = self::str($value);
        if ($value === null) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    private static function list(array $record, string $key): array
    {
        $items = is_array($record['detail'] ?? null) ? ($record['detail'][$key] ?? null) : null;

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    private static function positive(mixed $value): ?float
    {
        $value = self::float($value);

        return $value !== null && $value > 0 ? $value : null;
    }

    private static function float(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }

    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_float($value) || (is_string($value) && is_numeric($value)) ? (int) round((float) $value) : null;
    }

    private static function bool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    /** The user's own words, kept exactly; only an empty or blank text is null. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function str(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
