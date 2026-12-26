<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Import\ImportException;
use App\Domain\Import\Training\RawStore;
use App\Domain\Training\ActivityEdits;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Analytics\Streams;
use App\Models\Activity;

/**
 * An activity's streams cut down for charts (GET .../activities/{id}/streams): the stored
 * per-second samples (often 5,000, up to 70,000 and more) averaged into at most `points` bins of
 * equal sample count, one column per channel. Read from the raw store on request; nothing is
 * written. Kept off the activity payload itself because reading a long stream file costs more
 * than everything else on that screen together.
 *
 * - A channel the device did not record is null as a whole; a bin with no finite sample of a
 *   recorded channel is a null in its place (a dropout, not a zero).
 * - Speed is averaged and only then turned into a pace, so a bin's pace is distance over time;
 *   a bin that is mostly standing still has no pace (null), not a slow one. Pace and GAP exist
 *   on foot only; GAP per sample is Streams::gradeFactor (the derive's own model).
 * - `hr_zone` is each bin's HR zone (0-based) under the zone set valid on the activity's date,
 *   for the zone-coloured trace; `zones` carries those bounds.
 * - `latlng` is absolute position per bin, for a map marker that follows the chart: like the
 *   route track, it exists only on the activity's own screen.
 */
final class StreamChart
{
    public const DEFAULT_POINTS = 600;

    public const MIN_POINTS = 50;

    public const MAX_POINTS = 2000;

    /** Below this speed a sample is standing. */
    public const STANDING_MPS = 0.3;

    /**
     * What the activity payload says about the streams without reading them.
     *
     * @return array<string, mixed>
     */
    public static function meta(Activity $activity): array
    {
        $stream = $activity->stream;
        $reason = match (true) {
            $stream === null => $activity->streams_synced_at === null ? 'not_synced' : 'no_file',
            (bool) $stream->is_empty => 'empty',
            default => null,
        };

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'source_samples' => $stream?->sample_count,
            'keys' => $stream?->keys ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function payload(Context $ctx, Activity $activity, array $query): array
    {
        $unreadable = [];
        $points = self::DEFAULT_POINTS;
        $raw = $query['points'] ?? null;
        if ($raw !== null && $raw !== '') {
            if (is_scalar($raw) && preg_match('/^\d{1,5}$/', trim((string) $raw))) {
                $points = (int) $raw;
                if ($points < self::MIN_POINTS || $points > self::MAX_POINTS) {
                    $unreadable[] = 'points';
                    $points = max(self::MIN_POINTS, min(self::MAX_POINTS, $points));
                }
            } else {
                $unreadable[] = 'points';
            }
        }
        $date = $activity->local_date->format('Y-m-d');
        $set = ZoneSets::load()->on('hr', $date);

        return ['activity_id' => (int) $activity->getKey(), 'local_date' => $date, 'sport_type' => $activity->sport_type,
            'unreadable' => $unreadable, 'zones' => ['model' => 'hr', 'valid_from' => $set['valid_from'], 'zones' => $set['zones']]]
            + self::build($activity, $set['zones'], $points);
    }

    /**
     * @param  list<array<string, mixed>>  $hrZones  the set valid on the activity's date (ZoneSets)
     * @return array<string, mixed>
     */
    public static function build(Activity $activity, array $hrZones, int $points = self::DEFAULT_POINTS): array
    {
        $points = max(self::MIN_POINTS, min(self::MAX_POINTS, $points));
        $meta = self::meta($activity);
        $empty = ['available' => false, 'reason' => $meta['reason'], 'source_samples' => 0, 'points' => 0,
            'channels' => [], 'units' => null, 'cadence_steps_factor' => null, 'series' => null];
        if (! $meta['available'] && $meta['reason'] !== 'no_file') {
            return $empty;
        }
        try {
            $raw = ActivityEdits::streams($activity, RawStore::streams($activity));
        } catch (ImportException) {
            return ['reason' => 'unreadable'] + $empty;
        }
        if ($raw === null) {
            return ['reason' => 'no_file'] + $empty;
        }
        $clean = [];
        $time = self::channel($raw['time'] ?? null, null, $clean['time']);
        $n = $time === null ? 0 : count($time);
        if ($n < 2) {
            return ['reason' => 'no_time'] + $empty;
        }
        $distance = self::channel($raw['distance'] ?? null, $n, $clean['distance']);
        $hr = self::channel($raw['heartrate'] ?? null, $n, $clean['hr']);
        $velocity = self::channel($raw['velocity_smooth'] ?? null, $n, $clean['velocity']);
        $altitude = self::channel($raw['altitude'] ?? null, $n, $clean['altitude']);
        $grade = self::channel($raw['grade_smooth'] ?? null, $n, $clean['grade']);
        $cadence = self::channel($raw['cadence'] ?? null, $n, $clean['cadence']);
        $watts = self::channel($raw['watts'] ?? null, $n, $clean['watts']);
        $movingRaw = is_array($raw['moving'] ?? null) && $raw['moving'] !== [] ? array_values($raw['moving']) : null;
        $latlng = is_array($raw['latlng'] ?? null) && $raw['latlng'] !== [] ? array_values($raw['latlng']) : null;

        // the StreamSet fallbacks: a treadmill has distance and no speed, and grade may be missing
        if ($velocity === null && $distance !== null) {
            $velocity = [NAN];
            for ($i = 1; $i < $n; $i++) {
                $dt = $time[$i] - $time[$i - 1];
                $velocity[] = $dt > 0 && $dt <= Streams::MAX_SAMPLE_GAP_S ? ($distance[$i] - $distance[$i - 1]) / $dt : NAN;
            }
        }
        if ($grade === null && $altitude !== null && $distance !== null) {
            $grade = [0.0];
            for ($i = 1; $i < $n; $i++) {
                $dd = $distance[$i] - $distance[$i - 1];
                $g = $dd > 0.5 ? ($altitude[$i] - $altitude[$i - 1]) / $dd * 100.0 : 0.0;
                $grade[] = is_finite($g) ? $g : 0.0;
            }
            $clean['grade'] = true;
        }
        $foot = Sports::isFoot($activity->sport_type);
        $hasVelocity = self::recorded($velocity, false);
        $factor = $foot && $hasVelocity && $grade !== null ? Streams::gradeFactor($grade) : null;

        $cols = [
            'time_s' => [], 'distance_m' => $distance === null ? null : [], 'hr' => self::recorded($hr) ? [] : null,
            'velocity_mps' => $hasVelocity ? [] : null, 'pace_s_per_km' => $foot && $hasVelocity ? [] : null,
            'gap_s_per_km' => $foot && $hasVelocity ? [] : null, 'altitude_m' => self::recorded($altitude, false) ? [] : null,
            'cadence' => self::recorded($cadence) ? [] : null, 'grade_pct' => $grade === null ? null : [],
            'watts' => self::recorded($watts) ? [] : null, 'moving' => [], 'hr_zone' => self::recorded($hr) ? [] : null,
            'latlng' => $latlng === null ? null : [],
        ];
        $bins = min($points, $n);
        for ($b = 0; $b < $bins; $b++) {
            $lo = intdiv($b * $n, $bins);
            $hi = max($lo + 1, intdiv(($b + 1) * $n, $bins));
            $size = $hi - $lo;
            $moving = 0;
            $vSum = 0.0;
            $vN = 0;
            $gSum = 0.0;
            for ($i = $lo; $i < $hi; $i++) {
                $v = $velocity[$i] ?? NAN;
                $m = $movingRaw !== null ? (bool) ($movingRaw[$i] ?? true)
                    : ($velocity === null ? true : (is_nan($v) ? 0.0 : $v) > self::STANDING_MPS);
                $moving += $m ? 1 : 0;
                if (is_finite($v)) {
                    $vSum += $v;
                    $vN++;
                    if ($factor !== null) {
                        $gSum += $v * $factor[$i];
                    }
                }
            }
            $isMoving = $moving * 2 >= $size;
            $vMean = $vN > 0 ? $vSum / $vN : null;
            $gMean = $factor !== null && $vN > 0 ? $gSum / $vN : null;

            $cols['time_s'][] = round(self::mean($time, $lo, $hi, $clean['time']) ?? $time[$lo], 1);
            $cols['moving'][] = $isMoving;
            if ($cols['distance_m'] !== null) {
                $cols['distance_m'][] = self::r(self::mean($distance, $lo, $hi, $clean['distance']), 1);
            }
            if ($cols['hr'] !== null) {
                $h = self::mean($hr, $lo, $hi, $clean['hr']);
                $cols['hr'][] = self::r($h, 1);
                $cols['hr_zone'][] = ZoneSets::hrZoneOf($h, $hrZones);
            }
            if ($cols['velocity_mps'] !== null) {
                $cols['velocity_mps'][] = self::r($vMean, 3);
            }
            if ($cols['pace_s_per_km'] !== null) {
                $cols['pace_s_per_km'][] = $vMean !== null && $vMean > self::STANDING_MPS && $isMoving ? round(1000 / $vMean, 1) : null;
                $cols['gap_s_per_km'][] = $gMean !== null && $gMean > self::STANDING_MPS && $isMoving ? round(1000 / $gMean, 1) : null;
            }
            if ($cols['altitude_m'] !== null) {
                $cols['altitude_m'][] = self::r(self::mean($altitude, $lo, $hi, $clean['altitude']), 1);
            }
            if ($cols['cadence'] !== null) {
                $cols['cadence'][] = self::r(self::mean($cadence, $lo, $hi, $clean['cadence']), 1);
            }
            if ($cols['grade_pct'] !== null) {
                $cols['grade_pct'][] = self::r(self::mean($grade, $lo, $hi, $clean['grade']), 1);
            }
            if ($cols['watts'] !== null) {
                $cols['watts'][] = self::r(self::mean($watts, $lo, $hi, $clean['watts']), 0);
            }
            if ($cols['latlng'] !== null) {
                $p = $latlng[$lo] ?? null;
                $cols['latlng'][] = is_array($p) && count($p) === 2 && is_numeric($p[0]) && is_numeric($p[1])
                    ? [(float) $p[0], (float) $p[1]] : null;
            }
        }
        if ($factor === null && $cols['gap_s_per_km'] !== null) {
            $cols['gap_s_per_km'] = null; // no grade to adjust by
        }

        return [
            'available' => true,
            'reason' => null,
            'source_samples' => $n,
            'points' => $bins,
            'binning' => 'equal sample count; each bin is the mean of its finite samples',
            'channels' => array_keys(array_filter($cols, static fn ($c) => $c !== null)),
            'units' => ['time_s' => 's', 'distance_m' => 'm', 'hr' => 'bpm', 'velocity_mps' => 'm/s',
                'pace_s_per_km' => 's/km', 'gap_s_per_km' => 's/km', 'altitude_m' => 'm',
                'cadence' => $foot ? 'per_leg_per_min' : 'rpm', 'grade_pct' => '%', 'watts' => 'W'],
            // Strava counts a runner's cadence per leg; steps per minute are twice it.
            'cadence_steps_factor' => $foot ? 2 : null,
            'series' => $cols,
        ];
    }

    /**
     * A raw channel padded or cut to $n (null when absent). Strava's numbers stay as decoded; a
     * missing sample (null) becomes NAN, and $clean says whether there was none at all.
     *
     * @return list<float|int>|null
     */
    private static function channel(mixed $values, ?int $n = null, ?bool &$clean = null): ?array
    {
        $clean = false;
        if (! is_array($values) || $values === []) {
            return null;
        }
        $values = array_values($values);
        if ($n !== null && count($values) !== $n) {
            $values = array_pad(array_slice($values, 0, $n), $n, null);
        }
        $clean = ! in_array(null, $values, true);
        if (! $clean) {
            $values = array_map(static fn ($v) => is_int($v) || is_float($v) ? $v : NAN, $values);
        }

        return $values;
    }

    /** @param list<float>|null $values */
    private static function recorded(?array $values, bool $nonZero = true): bool
    {
        if ($values === null) {
            return false;
        }
        foreach ($values as $v) {
            if (is_finite($v) && (! $nonZero || $v != 0.0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mean of the finite samples in [lo, hi). A channel with no missing sample at all (the
     * usual case) is summed in one array_sum over the slice.
     *
     * @param  list<float>|null  $values
     */
    private static function mean(?array $values, int $lo, int $hi, bool $clean = false): ?float
    {
        if ($values === null) {
            return null;
        }
        if ($clean) {
            return array_sum(array_slice($values, $lo, $hi - $lo)) / ($hi - $lo);
        }
        $sum = 0.0;
        $k = 0;
        for ($i = $lo; $i < $hi; $i++) {
            $v = $values[$i];
            if (is_finite($v)) {
                $sum += $v;
                $k++;
            }
        }

        return $k === 0 ? null : $sum / $k;
    }

    private static function r(?float $v, int $digits): ?float
    {
        return $v === null ? null : round($v, $digits);
    }
}
