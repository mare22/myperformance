<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * A smoothed grade stream (percent) from distance and altitude, for sources that do not send one
 * (Garmin's FIT files; Strava sends grade_smooth). StreamSet's own fallback is the per-sample
 * rise over run, too noisy for GAP and NGP: here the altitude is smoothed as Streams::smooth()
 * does for descent, and the grade at a sample is the rise across about HALF_WINDOW_M of distance
 * on either side.
 *
 * Pure. Null where the grade is not known (no distance or altitude yet, or standing still: less
 * than MIN_SPAN_M covered across the window) - never 0, which is a measured flat.
 */
final class Grade
{
    /** Metres of distance on each side of a sample the grade is taken across. */
    public const HALF_WINDOW_M = 25.0;

    /** Under this much distance across the window there is no grade to speak of. */
    public const MIN_SPAN_M = 10.0;

    /**
     * @param  list<float|int|null>  $distance  cumulative metres
     * @param  list<float|int|null>  $altitude  metres
     * @return list<float|null>|null null when there is nothing to take a grade from
     */
    public static function smooth(array $distance, array $altitude): ?array
    {
        $n = count($distance);
        if ($n < 2 || count($altitude) !== $n) {
            return null;
        }
        $alt = array_map(static fn ($v) => is_int($v) || is_float($v) ? (float) $v : NAN, array_values($altitude));
        if (! array_filter($alt, 'is_finite')) {
            return null;
        }
        $alt = Streams::smooth($alt, Streams::ALT_SMOOTH_WINDOW);

        // cumulative distance carried over a dropout; before the first value it is unknown
        $d = [];
        $last = NAN;
        foreach (array_values($distance) as $v) {
            if (is_int($v) || is_float($v)) {
                $last = (float) $v;
            }
            $d[] = $last;
        }
        if (! array_filter($d, 'is_finite')) {
            return null;
        }

        $out = [];
        $a = 0;
        $b = 0;
        for ($i = 0; $i < $n; $i++) {
            if (! is_finite($d[$i]) || ! is_finite($alt[$i])) {
                $out[] = null;

                continue;
            }
            while ($a < $i && (! is_finite($d[$a]) || $d[$i] - $d[$a] > self::HALF_WINDOW_M)) {
                $a++;
            }
            $b = max($b, $i);
            while ($b + 1 < $n && is_finite($d[$b + 1]) && $d[$b + 1] - $d[$i] <= self::HALF_WINDOW_M) {
                $b++;
            }
            $span = $d[$b] - $d[$a];
            if ($span < self::MIN_SPAN_M || ! is_finite($alt[$a]) || ! is_finite($alt[$b])) {
                $out[] = null;

                continue;
            }
            $out[] = round(($alt[$b] - $alt[$a]) / $span * 100.0, 1);
        }

        return $out;
    }
}
