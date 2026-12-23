<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Garmin\Fit\FitDecoder;
use App\Domain\Garmin\Fit\FitFile;
use App\Domain\Garmin\Fit\GarminProducts;
use App\Domain\Sources\Data\RawFile;
use App\Domain\Sources\Data\StreamData;
use App\Domain\Training\Analytics\BestEfforts;
use App\Domain\Training\Analytics\Grade;
use App\Domain\Training\Analytics\Splits;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Analytics\StreamSet;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A Garmin FIT file into the app's stream shape and the rows the samples carry.
 * Pure. The channels are the keys Strava's streams use, so the derive, the
 * charts and the map read a Garmin session exactly like a Strava one:
 *
 * - `time` in seconds from the first sample: a pause is a jump, as in Strava's streams;
 * - `distance`, `velocity_smooth` (the enhanced speed, else the plain one), `altitude` (likewise),
 *   `heartrate`, `cadence` (with its fractional part; per leg on foot already, as FIT counts it),
 *   `watts`, `temp`, `latlng` (degrees from semicircles) and `grade_smooth` (Analytics\Grade);
 * - a sample FIT says nothing about is null, never 0; a channel never recorded is left out; there
 *   is no `moving` channel (StreamSet's speed rule decides);
 * - samples sharing a timestamp are one sample.
 *
 * Laps come from the FIT lap messages with ActivityMapper's zero rules; splits (on foot) and best
 * efforts (runs) are computed from the samples (Analytics\Splits, Analytics\BestEfforts) - empty
 * for other sports, since a Garmin row is only ever written by Garmin. The device is named from
 * the file's maker and product ("Garmin Forerunner 965").
 */
final class GarminStreams
{
    /** @param  array<string, mixed>  $activity  the activity's row (sport_type, distance_m, utc_offset_s...) */
    public function map(RawFile $file, array $activity): StreamData
    {
        if ($file->kind !== RawFile::FIT) {
            throw new InvalidArgumentException("GarminStreams reads FIT files, not {$file->kind}");
        }
        if ($file->empty || ! is_string($file->payload)) {
            return new StreamData([]);
        }

        return self::fromFit(FitDecoder::decode($file->payload), $activity);
    }

    /** @param  array<string, mixed>  $activity  the row: sport_type, distance_m, elevation_gain_m, utc_offset_s */
    public static function fromFit(FitFile $fit, array $activity): StreamData
    {
        $offset = is_int($activity['utc_offset_s'] ?? null) ? $activity['utc_offset_s'] : $fit->utcOffsetSeconds();
        $creator = $fit->creator();
        $device = GarminProducts::displayName($creator['manufacturer'], $creator['product'], $creator['product_name']);
        $samples = self::samples($fit->records());
        if ($samples === []) {
            return new StreamData([], self::laps($fit, $activity, [], $offset), [], [], $device, $offset);
        }

        $t0 = $samples[0]['timestamp'];
        $cols = ['time' => [], 'distance' => [], 'velocity_smooth' => [], 'altitude' => [], 'heartrate' => [],
            'cadence' => [], 'watts' => [], 'temp' => [], 'latlng' => []];
        foreach ($samples as $r) {
            $cols['time'][] = $r['timestamp'] - $t0;
            $cols['distance'][] = self::round($r['distance'] ?? null, 2);
            $cols['velocity_smooth'][] = self::round($r['enhanced_speed'] ?? $r['speed'] ?? null, 3);
            $cols['altitude'][] = self::round($r['enhanced_altitude'] ?? $r['altitude'] ?? null, 1);
            $cols['heartrate'][] = self::number($r['heart_rate'] ?? null);
            $cadence = self::number($r['cadence'] ?? null);
            $fraction = self::number($r['fractional_cadence'] ?? null);
            $cols['cadence'][] = $cadence === null ? null : $cadence + ($fraction ?? 0);
            $cols['watts'][] = self::number($r['power'] ?? null);
            $cols['temp'][] = self::number($r['temperature'] ?? null);
            $lat = $r['position_lat'] ?? null;
            $lng = $r['position_long'] ?? null;
            $cols['latlng'][] = is_int($lat) && is_int($lng)
                ? [round($lat * 180 / 2 ** 31, 7), round($lng * 180 / 2 ** 31, 7)]
                : null;
        }
        $channels = ['time' => $cols['time']];
        foreach ($cols as $key => $values) {
            if ($key !== 'time' && array_filter($values, fn ($v) => $v !== null) !== []) {
                $channels[$key] = $values;
            }
        }
        if (isset($channels['distance'], $channels['altitude'])) {
            $grade = Grade::smooth($channels['distance'], $channels['altitude']);
            if ($grade !== null && array_filter($grade, fn ($v) => $v !== null) !== []) {
                $channels['grade_smooth'] = $grade;
            }
        }

        $sport = is_string($activity['sport_type'] ?? null) ? $activity['sport_type'] : '';
        $set = StreamSet::build($channels);
        $splits = $set !== null && in_array($sport, Sports::FOOT, true) ? (Splits::metric($set) ?? []) : [];
        $efforts = $set !== null && in_array($sport, Sports::RUNS, true) ? BestEfforts::fromStreams($set) : [];
        foreach ($efforts as $k => $effort) {
            $efforts[$k]['start_local'] = self::wallClock($t0 + $channels['time'][$effort['start_index']], $offset);
        }

        return new StreamData(
            $channels,
            self::laps($fit, $activity, array_column($samples, 'timestamp'), $offset),
            $splits,
            $efforts,
            $device,
            $offset,
        );
    }

    /**
     * The records with a timestamp, in time order, one per second: a record that repeats the
     * previous one's timestamp fills in what that one left empty.
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private static function samples(array $records): array
    {
        $records = array_values(array_filter($records, fn (array $r) => is_int($r['timestamp'] ?? null)));
        usort($records, fn (array $a, array $b) => $a['timestamp'] <=> $b['timestamp']); // stable
        $out = [];
        foreach ($records as $r) {
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['timestamp'] === $r['timestamp']) {
                foreach ($r as $key => $value) {
                    if ($value !== null && ($out[$last][$key] ?? null) === null) {
                        $out[$last][$key] = $value;
                    }
                }

                continue;
            }
            $out[] = $r;
        }

        return $out;
    }

    /**
     * Laps keyed by lap_index from 1, in the shape of ActivityMapper::laps: on an activity without
     * a distance a lap's 0 m is not a measurement; without a climb a lap's 0 m of ascent neither.
     *
     * @param  array<string, mixed>  $activity
     * @param  list<int>  $times  the samples' timestamps, for each lap's first and last sample
     * @return array<int, array<string, mixed>>
     */
    private static function laps(FitFile $fit, array $activity, array $times, ?int $offset): array
    {
        $measured = ($activity['distance_m'] ?? null) !== null;
        $climbs = ($activity['elevation_gain_m'] ?? null) !== null;
        $rows = [];
        foreach ($fit->laps() as $i => $lap) {
            $start = is_int($lap['start_time'] ?? null) ? $lap['start_time'] : null;
            $end = is_int($lap['timestamp'] ?? null) ? $lap['timestamp'] : null;
            $distance = self::number($lap['total_distance'] ?? null);
            $ascent = self::number($lap['total_ascent'] ?? null);
            $cadence = self::number($lap['avg_cadence'] ?? null);
            $fraction = self::number($lap['avg_fractional_cadence'] ?? null);
            [$from, $to] = self::span($times, $start, $end);
            $rows[$i + 1] = [
                'strava_lap_id' => null,
                'name' => null,
                'split' => null,
                'start_local' => $start === null ? null : self::wallClock($start, $offset),
                'distance_m' => $measured ? $distance : self::positive($distance),
                'elapsed_time_s' => self::int($lap['total_elapsed_time'] ?? null),
                'moving_time_s' => self::int($lap['total_timer_time'] ?? null),
                'avg_speed_mps' => $measured ? self::number($lap['enhanced_avg_speed'] ?? $lap['avg_speed'] ?? null) : null,
                'max_speed_mps' => $measured ? self::number($lap['enhanced_max_speed'] ?? $lap['max_speed'] ?? null) : null,
                'avg_hr' => self::number($lap['avg_heart_rate'] ?? null),
                'max_hr' => self::number($lap['max_heart_rate'] ?? null),
                'avg_cadence' => $cadence === null ? null : $cadence + ($fraction ?? 0),
                'avg_watts' => self::number($lap['avg_power'] ?? null),
                'elevation_gain_m' => $climbs ? $ascent : self::positive($ascent),
                'start_index' => $from,
                'end_index' => $to,
                'pace_zone' => null,
            ];
        }

        return $rows;
    }

    /**
     * The first sample at or after $start and the last at or before $end.
     *
     * @param  list<int>  $times
     * @return array{0: ?int, 1: ?int}
     */
    private static function span(array $times, ?int $start, ?int $end): array
    {
        if ($times === [] || $start === null) {
            return [null, null];
        }
        $from = null;
        $to = null;
        foreach ($times as $i => $t) {
            if ($from === null && $t >= $start) {
                $from = $i;
            }
            if ($end === null || $t <= $end) {
                $to = $i;
            }
        }
        if ($from === null || $to === null || $to < $from) {
            return [null, null];
        }

        return [$from, $to];
    }

    /** Unix seconds on the activity's wall clock ("Y-m-d H:i:s"), or null without an offset. */
    private static function wallClock(int $unix, ?int $offset): ?string
    {
        return $offset === null ? null : CarbonImmutable::createFromTimestampUTC($unix + $offset)->format('Y-m-d H:i:s');
    }

    private static function number(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    private static function round(mixed $value, int $digits): ?float
    {
        return is_int($value) || is_float($value) ? round((float) $value, $digits) : null;
    }

    private static function positive(int|float|null $value): ?float
    {
        return $value !== null && $value > 0 ? (float) $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) || is_float($value) ? (int) round($value) : null;
    }
}
