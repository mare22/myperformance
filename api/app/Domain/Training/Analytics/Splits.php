<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * Per-kilometre splits from a stream, in the shape of Strava's splits_metric
 * (Import\Training\ActivityMapper::splits), for sources that do not send them (Garmin). Each full
 * kilometre, then the rest as a last, shorter split; a sample that crosses a boundary is shared
 * between the two splits in proportion to its distance.
 *
 * - elapsed time counts pauses (the time stream's own jumps), moving time only moving samples;
 * - average speed is the split's distance over its moving time, GAP speed the flat-equivalent
 *   distance over the same (Streams::gapSpeed), HR time-weighted over the moving samples;
 * - elevation difference is the altitude at the split's end minus its start.
 *
 * Pure. Null when the stream has no distance; a figure the stream cannot support is null.
 */
final class Splits
{
    public const SPLIT_M = 1000.0;

    /** A last split shorter than this is not a split. */
    public const MIN_LAST_M = 1.0;

    /** @return array<int, array<string, mixed>>|null keyed by split_index, from 1 */
    public static function metric(StreamSet $s): ?array
    {
        if ($s->distance === null) {
            return null;
        }
        $d = self::carried($s->distance);
        $first = null;
        foreach ($d as $i => $v) {
            if (is_finite($v)) {
                $first = $i;
                break;
            }
        }
        if ($first === null) {
            return null;
        }
        $gap = Streams::gapSpeed($s);
        $start = $d[$first];
        $total = $d[$s->n - 1] - $start;
        if ($total < self::MIN_LAST_M) {
            return null;
        }

        $splits = [];
        $acc = self::fresh(self::altitudeAt($s, $first, 1.0));
        $boundary = self::SPLIT_M;
        for ($i = $first + 1; $i < $s->n; $i++) {
            $from = $d[$i - 1] - $start;
            $to = $d[$i] - $start;
            $step = max(0.0, $to - $from);
            $elapsed = max(0.0, $s->time[$i] - $s->time[$i - 1]);
            $moving = $s->moving[$i] ? $s->dt[$i] : 0.0;
            $done = 0.0; // the share of this sample already given to earlier splits

            while ($step > 0 && $to >= $boundary) {
                $upTo = ($boundary - $from) / $step; // how far into this sample the boundary lies
                self::add($acc, $s, $gap, $i, $upTo - $done, $elapsed, $moving);
                $splits[] = self::row($acc, self::SPLIT_M, self::altitudeAt($s, $i, $upTo));
                $acc = self::fresh(self::altitudeAt($s, $i, $upTo));
                $done = $upTo;
                $boundary += self::SPLIT_M;
            }
            self::add($acc, $s, $gap, $i, 1.0 - $done, $elapsed, $moving);
        }
        $rest = $total - ($boundary - self::SPLIT_M);
        if ($rest >= self::MIN_LAST_M) {
            $splits[] = self::row($acc, $rest, self::altitudeAt($s, $s->n - 1, 1.0));
        }

        $out = [];
        foreach ($splits as $k => $row) {
            $out[$k + 1] = $row;
        }

        return $out;
    }

    /** @return array<string, float|null> */
    private static function fresh(?float $altitude): array
    {
        return ['elapsed' => 0.0, 'moving' => 0.0, 'gap_m' => 0.0, 'hr_sum' => 0.0, 'hr_s' => 0.0, 'alt_start' => $altitude, 'has_gap' => 0.0];
    }

    /**
     * @param  array<string, float|null>  $acc
     * @param  list<float>|null  $gap
     */
    private static function add(array &$acc, StreamSet $s, ?array $gap, int $i, float $share, float $elapsed, float $moving): void
    {
        $acc['elapsed'] += $elapsed * $share;
        $acc['moving'] += $moving * $share;
        if ($moving > 0) {
            if ($gap !== null && is_finite($gap[$i])) {
                $acc['gap_m'] += $gap[$i] * $moving * $share;
                $acc['has_gap'] = 1.0;
            }
            $hr = $s->hr[$i] ?? NAN;
            if (is_finite($hr)) {
                $acc['hr_sum'] += $hr * $moving * $share;
                $acc['hr_s'] += $moving * $share;
            }
        }
    }

    /**
     * @param  array<string, float|null>  $acc
     * @return array<string, mixed>
     */
    private static function row(array $acc, float $distance, ?float $altitudeEnd): array
    {
        $moving = $acc['moving'];

        return [
            'distance_m' => round($distance, 1),
            'elapsed_time_s' => (int) round($acc['elapsed']),
            'moving_time_s' => (int) round($moving),
            'elevation_difference_m' => $acc['alt_start'] === null || $altitudeEnd === null ? null : round($altitudeEnd - $acc['alt_start'], 1),
            'avg_speed_mps' => $moving > 0 ? round($distance / $moving, 3) : null,
            'avg_gap_speed_mps' => $moving > 0 && $acc['has_gap'] > 0 ? round($acc['gap_m'] / $moving, 3) : null,
            'avg_hr' => $acc['hr_s'] > 0 ? round($acc['hr_sum'] / $acc['hr_s'], 1) : null,
            'pace_zone' => null,
        ];
    }

    /** The altitude a fraction of the way from sample $i-1 to $i, or null when it is not known. */
    private static function altitudeAt(StreamSet $s, int $i, float $fraction): ?float
    {
        if ($s->altitude === null) {
            return null;
        }
        $here = $s->altitude[$i];
        $before = $i > 0 ? $s->altitude[$i - 1] : $here;
        if (! is_finite($here)) {
            return null;
        }
        if (! is_finite($before)) {
            return $here;
        }

        return $before + ($here - $before) * $fraction;
    }

    /**
     * @param  list<float>  $values
     * @return list<float> a cumulative channel carried over its dropouts (NAN before the first value)
     */
    private static function carried(array $values): array
    {
        $out = [];
        $last = NAN;
        foreach ($values as $v) {
            if (is_finite($v)) {
                $last = $v;
            }
            $out[] = $last;
        }

        return $out;
    }
}
