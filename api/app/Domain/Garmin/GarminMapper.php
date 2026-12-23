<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Import\Training\ActivityMapper as StravaRecordMapper;
use App\Domain\Sources\SportFamily;
use App\Domain\Training\Analytics\Sports;
use Carbon\CarbonImmutable;

/**
 * A Garmin activity record (`{summary, detail, fetched}`: the Personal API's list summary, its
 * activity detail and when each was fetched) into the activities row.
 * Pure: no database, no clock. The app's rules, as StravaRecordMapper applies them to
 * Strava's records:
 *
 * - SI units as Garmin sends them (metres, seconds, m/s); a 0 that means "measured nothing" is
 *   null: no distance (and so no speeds) on a gym session, no climb indoors or off foot;
 * - `sport_type` and `trainer` from GarminSports; `start_local`/`local_date` are the activity's own
 *   wall clock (`startTimeLocal`), `start_utc` is `startTimeGMT`;
 * - cadence as the app stores Strava's: per leg on foot, so Garmin's steps per minute are halved;
 *   bike and swim cadence as they are;
 * - Garmin's watch RPE (`directWorkoutRpe`, 10-100) on Strava's 1-10 scale.
 *
 * The detail's `summaryDTO` wins over the list summary where both have a figure (it is the later,
 * fuller fetch); a null never erases. `device_name` is left out: it comes from the FIT file
 * (GarminStreams), and a key left out leaves the column alone. Laps, splits and best efforts come
 * from the FIT file too.
 */
final class GarminMapper
{
    /** Activity::WORKOUT_RACE: Strava's workout_type for a race. */
    private const WORKOUT_RACE = 1;

    /**
     * The activities row, or null when the record has no id or no start time. A key left out leaves
     * that column as it is; a null clears it.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>|null
     */
    public function activity(array $record): ?array
    {
        $summary = self::map($record['summary'] ?? null);
        $detail = self::map($record['detail'] ?? null);
        $dto = self::map($detail['summaryDTO'] ?? null);
        $fetched = self::map($record['fetched'] ?? null);
        // the detail's figure, else the list's (the list names some figures differently)
        $pick = fn (string $detailKey, ?string $listKey = null) => $dto[$detailKey] ?? $summary[$listKey ?? $detailKey] ?? null;

        $id = self::int($summary['activityId'] ?? $detail['activityId'] ?? null);
        $gmt = self::wallClock($pick('startTimeGMT'));
        $local = self::wallClock($pick('startTimeLocal'));
        if ($id === null || $id <= 0 || $gmt === null || $local === null) {
            return null;
        }
        $startUtc = CarbonImmutable::parse($gmt, 'UTC');

        $type = self::str(self::map($summary['activityType'] ?? null)['typeKey'] ?? self::map($detail['activityTypeDTO'] ?? null)['typeKey'] ?? null);
        $sport = GarminSports::map($type);
        $sportType = $sport['sport_type'];
        $trainer = $sport['trainer'];
        $manual = self::bool($summary['manualActivity'] ?? $summary['isManualActivity'] ?? self::map($detail['metadataDTO'] ?? null)['manualActivity'] ?? null);
        $event = self::str(self::map($summary['eventType'] ?? null)['typeKey'] ?? self::map($detail['eventTypeDTO'] ?? null)['typeKey'] ?? null);
        $privacy = self::str(self::map($summary['privacy'] ?? null)['typeKey'] ?? self::map($detail['accessControlRuleDTO'] ?? null)['typeKey'] ?? null);
        $zone = self::map($detail['timeZoneUnitDTO'] ?? null);

        $distance = self::positive($pick('distance'));
        [$high, $low] = self::altitude($pick('maxElevation'), $pick('minElevation'));
        $where = ['trainer' => $trainer, 'manual' => $manual, 'elev_high' => $high, 'elev_low' => $low];
        $avgHr = self::float($pick('averageHR'));
        $watts = self::float($pick('averagePower', 'avgPower'));

        return [
            'garmin_activity_id' => $id,
            'strava_id' => null,
            'source' => 'garmin',
            'name' => self::text($summary['activityName'] ?? $detail['activityName'] ?? null),
            'description' => self::text($summary['description'] ?? $detail['description'] ?? null),
            'sport_type' => $sportType,
            'workout_type' => $event === 'race' ? self::WORKOUT_RACE : null,
            'start_utc' => $startUtc,
            'start_local' => $local,
            'local_date' => substr($local, 0, 10),
            'timezone' => self::str($zone['timeZone'] ?? $zone['unitKey'] ?? null),
            'utc_offset_s' => CarbonImmutable::parse($local, 'UTC')->getTimestamp() - $startUtc->getTimestamp(),
            'distance_m' => $distance,
            'moving_time_s' => self::int($pick('movingDuration')),
            'elapsed_time_s' => self::int($pick('elapsedDuration') ?? $pick('duration')),
            'elevation_gain_m' => StravaRecordMapper::climb($sportType, ['total_elevation_gain' => self::float($pick('elevationGain'))] + $where),
            'elevation_loss_m' => StravaRecordMapper::climb($sportType, ['total_elevation_gain' => self::float($pick('elevationLoss'))] + $where),
            'elev_high_m' => $high,
            'elev_low_m' => $low,
            'avg_speed_mps' => $distance === null ? null : self::float($pick('averageSpeed')),
            'max_speed_mps' => $distance === null ? null : self::float($pick('maxSpeed')),
            'avg_hr' => $avgHr,
            'max_hr' => self::float($pick('maxHR')),
            'has_heartrate' => $avgHr !== null,
            'avg_cadence' => self::cadence($sportType, $pick),
            'avg_watts' => $watts,
            'weighted_avg_watts' => self::float($pick('normalizedPower', 'normPower')),
            'device_watts' => $watts === null ? null : true,
            'kilojoules' => null,
            'calories' => self::float($pick('calories')),
            'suffer_score' => null,
            'perceived_exertion' => self::rpe($pick('directWorkoutRpe')),
            'has_gps' => ($summary['hasPolyline'] ?? null) === true
                || (self::float($pick('startLatitude')) !== null && self::float($pick('startLongitude')) !== null),
            'trainer' => $trainer,
            'commute' => null,
            'manual' => $manual,
            'is_private' => $privacy === null ? null : $privacy === 'private',
            'visibility' => $privacy,
            'external_id' => null,
            'upload_id' => null,
            'pr_count' => null,
            'achievement_count' => null,
            'summary_polyline' => null,
            'summary_synced_at' => self::instant($fetched['summary'] ?? null),
            'detail_synced_at' => $detail === [] ? null : self::instant($fetched['detail'] ?? null),
        ];
    }

    /** The sport's cadence as the app stores it: per leg on foot (half Garmin's steps per minute). */
    private static function cadence(string $sportType, \Closure $pick): ?float
    {
        if (in_array($sportType, Sports::FOOT, true)) {
            $steps = self::positive($pick('averageRunCadence', 'averageRunningCadenceInStepsPerMinute'));

            return $steps === null ? null : $steps / 2;
        }

        return match (SportFamily::of($sportType)) {
            SportFamily::RIDE => self::positive($pick('averageBikeCadence', 'averageBikingCadenceInRevPerMinute')),
            SportFamily::SWIM => self::positive($pick('averageSwimCadence', 'averageSwimCadenceInStrokesPerMinute')),
            default => null,
        };
    }

    /** Garmin's RPE (10, 20 ... 100 for 1 to 10) on Strava's 1-10 scale; anything else is not a rating. */
    private static function rpe(mixed $value): ?float
    {
        $value = self::float($value);
        if ($value === null || $value < 10 || $value > 100) {
            return null;
        }

        return round($value / 10, 1);
    }

    /**
     * The 0/0 pair a device without altitude reports reads as absent (StravaRecordMapper's rule).
     *
     * @return array{0: ?float, 1: ?float}
     */
    private static function altitude(mixed $high, mixed $low): array
    {
        $high = self::float($high);
        $low = self::float($low);

        return $high === null || ($high == 0 && ! $low) ? [null, null] : [$high, $low];
    }

    /** "2026-12-20 07:20:00" or "2026-12-20T07:20:00.0" -> "2026-12-20 07:20:00". */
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

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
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
