<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * Per-second stream processing: the numbers Strava does not give.
 * Grade adjusted pace, NGP, descent with smoothing and hysteresis,
 * VAM, time in zone from explicit bounds, aerobic decoupling, efficiency factor and %HRR.
 *
 * Pure: a StreamSet in, numbers out. Every result is null (or an empty map) when the stream
 * cannot support it - missing is never zero.
 */
final class Streams
{
    /** A gap longer than this in the time stream is a pause or a dropout, not training time. */
    public const MAX_SAMPLE_GAP_S = 20.0;

    /** Altitude smoothing window (samples) and the hysteresis before a change counts. */
    public const ALT_SMOOTH_WINDOW = 7;

    public const ALT_HYSTERESIS_M = 2.0;

    /** Minetti et al. (2002): energy cost of running in J/kg/m by gradient, quintic in the gradient. */
    public const MINETTI = [155.4, -30.4, -43.3, 46.3, 19.5, 3.6];

    public const FLAT_COST = 3.6;

    /** The polynomial holds roughly between -45 % and +45 %; gradients are clamped there. */
    public const GRADE_CLAMP = 0.45;

    /** Only this share of Minetti's downhill saving is credited (braking, not aerobic cost, limits). */
    public const DOWNHILL_DAMPING = 0.40;

    /** Rolling window for normalised graded pace, mirroring normalised power. */
    public const NGP_WINDOW_S = 30;

    /** VAM counts only samples at or above this grade. */
    public const VAM_MIN_GRADE_PCT = 3.0;

    // ------------------------------------------------------------------ elevation

    /**
     * Moving average with edge padding after interpolating dropouts.
     * A list shorter than the window comes back untouched, gaps and all.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    public static function smooth(array $values, int $window): array
    {
        $n = count($values);
        if ($window <= 1 || $n < $window) {
            return $values;
        }
        $filled = $values;
        $badIdx = [];
        $goodIdx = [];
        $goodVal = [];
        foreach ($values as $i => $v) {
            if (is_finite($v)) {
                $goodIdx[] = (float) $i;
                $goodVal[] = $v;
            } else {
                $badIdx[] = $i;
            }
        }
        if ($goodIdx === []) {
            return $filled;
        }
        if ($badIdx !== []) {
            $fill = Num::interp(array_map('floatval', $badIdx), $goodIdx, $goodVal);
            foreach ($badIdx as $k => $i) {
                $filled[$i] = $fill[$k];
            }
        }
        $half = intdiv($window, 2);
        $padded = array_merge(
            array_fill(0, $half, $filled[0]),
            $filled,
            array_fill(0, $half, $filled[$n - 1]),
        );

        return array_slice(self::rolling($padded, $window), 0, $n);
    }

    /**
     * np.convolve(values, ones(w)/w, mode="valid"): each output is the window's samples times 1/w,
     * summed in order.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    private static function rolling(array $values, int $window): array
    {
        $kernel = 1.0 / $window;
        $out = [];
        $count = count($values) - $window + 1;
        for ($k = 0; $k < $count; $k++) {
            $s = 0.0;
            for ($j = 0; $j < $window; $j++) {
                $s += $values[$k + $j] * $kernel;
            }
            $out[] = $s;
        }

        return $out;
    }

    /**
     * Gain and loss in metres, smoothed and hysteresis-filtered so GPS noise is not climbing.
     *
     * @return array{0: ?float, 1: ?float} [gain, loss]
     */
    public static function elevationChange(StreamSet $stream): array
    {
        if (! $stream->hasAltitude()) {
            return [null, null];
        }
        $alt = self::smooth($stream->altitude, self::ALT_SMOOTH_WINDOW);
        $gain = 0.0;
        $loss = 0.0;
        $anchor = $alt[0];
        $count = count($alt);
        for ($i = 1; $i < $count; $i++) {
            $delta = $alt[$i] - $anchor;
            if ($delta >= self::ALT_HYSTERESIS_M) {
                $gain += $delta;
                $anchor = $alt[$i];
            } elseif ($delta <= -self::ALT_HYSTERESIS_M) {
                $loss += -$delta;
                $anchor = $alt[$i];
            }
        }

        // Rounded the NumPy way, as the reference figures are (see Num).
        return [Num::npRound($gain, 1), Num::npRound($loss, 1)];
    }

    /** Vertical ascent metres per hour, measured only while climbing (>= 2 min of it). */
    public static function vam(StreamSet $stream, float $minGradePct = self::VAM_MIN_GRADE_PCT): ?float
    {
        if (! $stream->hasAltitude() || $stream->grade === null) {
            return null;
        }
        $alt = self::smooth($stream->altitude, self::ALT_SMOOTH_WINDOW);
        $seconds = [];
        $climb = [];
        foreach ($alt as $i => $a) {
            $dAlt = $i === 0 ? $a - $alt[0] : $a - $alt[$i - 1];
            if ($stream->grade[$i] >= $minGradePct && $dAlt > 0 && $stream->dt[$i] > 0) {
                $seconds[] = $stream->dt[$i];
                $climb[] = $dAlt;
            }
        }
        $total = Num::npSum($seconds);
        if ($total < 120) {
            return null;
        }

        return Num::round(Num::npSum($climb) / $total * 3600.0, 1);
    }

    // ------------------------------------------------------------------ grade adjusted pace

    /**
     * Multiplier from actual speed to flat-equivalent speed, per grade in percent (NAN reads as flat).
     *
     * @param  list<float>  $gradePct
     * @return list<float>
     */
    public static function gradeFactor(array $gradePct): array
    {
        [$a, $b, $c, $d, $e, $f] = self::MINETTI;
        $out = [];
        foreach ($gradePct as $g) {
            $g = (float) $g;
            if (is_nan($g)) {
                $g = 0.0;
            } elseif (is_infinite($g)) {
                $g = $g > 0 ? PHP_FLOAT_MAX : -PHP_FLOAT_MAX;
            }
            $i = min(max($g / 100.0, -self::GRADE_CLAMP), self::GRADE_CLAMP);
            $cost = $a * $i ** 5 + $b * $i ** 4 + $c * $i ** 3 + $d * ($i * $i) + $e * $i + $f;
            $factor = $cost / self::FLAT_COST;
            if ($factor < 1.0) {
                // Damp the (physiologically real but biomechanically unreachable) downhill gain.
                $factor = 1.0 - self::DOWNHILL_DAMPING * (1.0 - $factor);
            }
            $out[] = $factor;
        }

        return $out;
    }

    /**
     * Per-sample grade adjusted speed in m/s (missing velocity reads as 0), or null without velocity.
     *
     * @return list<float>|null
     */
    public static function gapSpeed(StreamSet $stream): ?array
    {
        if (! $stream->hasVelocity()) {
            return null;
        }
        $velocity = self::zeroNan($stream->velocity);
        if ($stream->grade === null) {
            return $velocity;
        }
        $factor = self::gradeFactor($stream->grade);
        $out = [];
        foreach ($velocity as $i => $v) {
            $out[] = $v * $factor[$i];
        }

        return $out;
    }

    /**
     * Average GAP speed, flat-equivalent distance and the time-weighted grade over moving samples.
     * `_real_distance_m` and `_moving_seconds` say how much the averages cover.
     *
     * @return array<string, float|null>
     */
    public static function gapSummary(StreamSet $stream): array
    {
        $none = ['gap_average_speed' => null, 'gap_distance_m' => null, 'normalized_grade_pct' => null];
        $gap = self::gapSpeed($stream);
        if ($gap === null) {
            return $none;
        }
        $mask = self::movingMask($stream);
        $dt = self::pick($stream->dt, $mask);
        $seconds = Num::npSum($dt);
        if ($seconds < 60) {
            return $none;
        }
        $velocity = self::zeroNan($stream->velocity);
        $flat = [];
        $real = [];
        foreach ($mask as $k => $i) {
            $flat[] = $gap[$i] * $dt[$k];
            $real[] = $velocity[$i] * $dt[$k];
        }
        $flatMetres = Num::npSum($flat);
        $realMetres = Num::npSum($real);
        $gradePct = null;
        if ($stream->grade !== null) {
            $gradePct = Num::round(Num::npAverage(self::zeroNan(self::pick($stream->grade, $mask)), $dt), 2);
        }

        return [
            'gap_average_speed' => Num::round($flatMetres / $seconds, 4),
            'gap_distance_m' => Num::round($flatMetres, 1),
            'normalized_grade_pct' => $gradePct,
            '_real_distance_m' => Num::round($realMetres, 1),
            '_moving_seconds' => Num::round($seconds, 1),
        ];
    }

    /** NGP as a 4th-power mean of 30 s rolling GAP speed (normalised-power style), m/s. */
    public static function normalizedGradedSpeed(StreamSet $stream): ?float
    {
        $gap = self::gapSpeed($stream);
        if ($gap === null) {
            return null;
        }
        $mask = self::movingMask($stream);
        if (Num::npSum(self::pick($stream->dt, $mask)) < 300) {
            return null;
        }
        $values = self::pick($gap, $mask);
        if (count($values) < self::NGP_WINDOW_S) {
            return null;
        }
        $fourth = [];
        foreach (self::rolling($values, self::NGP_WINDOW_S) as $r) {
            if ($r > 0) {
                $fourth[] = $r ** 4;
            }
        }
        if ($fourth === []) {
            return null;
        }

        return Num::round((Num::npSum($fourth) / count($fourth)) ** 0.25, 4);
    }

    // ------------------------------------------------------------------ time in zone

    /**
     * Seconds per HR zone (zone index => seconds) over every sample with a heart rate above 30.
     * Elapsed rather than moving time, as Garmin and Strava count it.
     *
     * @param  list<HrZone>  $zones
     * @return array<int, float>
     */
    public static function hrZoneTime(StreamSet $stream, array $zones): array
    {
        if (! $stream->hasHr() || $zones === []) {
            return [];
        }
        $out = [];
        foreach ($zones as $zone) {
            $sel = [];
            foreach ($stream->hr as $i => $hr) {
                if (is_finite($hr) && $stream->dt[$i] > 0 && $hr > 30 && $hr >= $zone->lo
                    && (is_finite($zone->hi) ? $hr < $zone->hi : true)) {
                    $sel[] = $stream->dt[$i];
                }
            }
            $out[$zone->index] = Num::round(Num::npSum($sel), 1);
        }

        return $out;
    }

    /**
     * Seconds per pace zone over moving samples faster than 0.5 m/s, by GAP or by raw speed.
     *
     * @param  list<PaceZone>  $zones
     * @return array<int, float>
     */
    public static function paceZoneTime(StreamSet $stream, array $zones, bool $useGap = true): array
    {
        if ($zones === []) {
            return [];
        }
        $speed = $useGap ? self::gapSpeed($stream)
            : ($stream->hasVelocity() ? self::zeroNan($stream->velocity) : null);
        if ($speed === null) {
            return [];
        }
        $secPerKm = [];
        $valid = [];
        foreach ($speed as $i => $s) {
            $valid[$i] = $stream->moving[$i] && $stream->dt[$i] > 0 && $s > 0.5;
            $secPerKm[$i] = $s > 0 ? 1000.0 / $s : INF;
        }
        $out = [];
        foreach ($zones as $zone) {
            $fast = $zone->fastSPerKm > 0 ? $zone->fastSPerKm : 0.0;
            $slow = $zone->slowSPerKm;
            $sel = [];
            foreach ($secPerKm as $i => $p) {
                if ($valid[$i] && $p >= $fast && $p < $slow) {
                    $sel[] = $stream->dt[$i];
                }
            }
            $out[$zone->index] = Num::round(Num::npSum($sel), 1);
        }

        return $out;
    }

    // ------------------------------------------------------------------ decoupling and efficiency

    /**
     * Percent drift in GAP speed per heartbeat from the first half to the second (Pa:HR).
     * Needs 20 minutes of usable samples and 5 in each half; positive means the second half
     * cost more beats for the pace.
     */
    public static function decoupling(StreamSet $stream): ?float
    {
        $gap = self::gapSpeed($stream);
        if ($gap === null || ! $stream->hasHr()) {
            return null;
        }
        $idx = [];
        foreach ($stream->dt as $i => $d) {
            $hr = $stream->hr[$i];
            if ($stream->moving[$i] && $d > 0 && is_finite($hr) && $hr > 60 && $gap[$i] > 0.5) {
                $idx[] = $i;
            }
        }
        $dt = self::pick($stream->dt, $idx);
        if (Num::npSum($dt) < 1200) {
            return null;
        }
        $cumulative = [];
        $run = 0.0;
        foreach ($dt as $d) {
            $run += $d;
            $cumulative[] = $run;
        }
        $half = $cumulative[count($cumulative) - 1] / 2.0;
        $first = [];
        $second = [];
        foreach ($cumulative as $k => $c) {
            if ($c <= $half) {
                $first[] = $k;
            } else {
                $second[] = $k;
            }
        }
        if (Num::npSum(self::pick($dt, $first)) < 300 || Num::npSum(self::pick($dt, $second)) < 300) {
            return null;
        }
        $speed = self::pick($gap, $idx);
        $hr = self::pick($stream->hr, $idx);
        $ratio = static function (array $sel) use ($speed, $hr, $dt): float {
            $w = self::pick($dt, $sel);
            $meanSpeed = Num::npAverage(self::pick($speed, $sel), $w);
            $meanHr = Num::npAverage(self::pick($hr, $sel), $w);

            return $meanHr > 0 ? $meanSpeed / $meanHr : 0.0;
        };
        $firstRatio = $ratio($first);
        $secondRatio = $ratio($second);
        if ($firstRatio <= 0) {
            return null;
        }

        return Num::round(($firstRatio - $secondRatio) / $firstRatio * 100.0, 2);
    }

    /** GAP metres per minute per heartbeat over moving samples (needs 10 minutes of them). */
    public static function efficiencyFactor(StreamSet $stream): ?float
    {
        $gap = self::gapSpeed($stream);
        if ($gap === null || ! $stream->hasHr()) {
            return null;
        }
        $idx = [];
        foreach ($stream->dt as $i => $d) {
            $hr = $stream->hr[$i];
            if ($stream->moving[$i] && $d > 0 && is_finite($hr) && $hr > 60) {
                $idx[] = $i;
            }
        }
        $dt = self::pick($stream->dt, $idx);
        if (Num::npSum($dt) < 600) {
            return null;
        }
        $meanSpeed = Num::npAverage(self::pick($gap, $idx), $dt);
        $meanHr = Num::npAverage(self::pick($stream->hr, $idx), $dt);
        if ($meanHr <= 0) {
            return null;
        }

        return Num::round($meanSpeed * 60.0 / $meanHr, 4);
    }

    /** Average heart rate as a percentage of heart-rate reserve (needs a minute of samples). */
    public static function hrReserveAvg(StreamSet $stream, float $hrRest, float $hrMax): ?float
    {
        if (! $stream->hasHr() || $hrMax <= $hrRest) {
            return null;
        }
        $idx = self::hrMask($stream, 30.0);
        $dt = self::pick($stream->dt, $idx);
        if (Num::npSum($dt) < 60) {
            return null;
        }
        $meanHr = Num::npAverage(self::pick($stream->hr, $idx), $dt);

        return Num::round(($meanHr - $hrRest) / ($hrMax - $hrRest) * 100.0, 2);
    }

    /** Seconds of samples carrying a heart rate above 30 bpm, or null without a heart-rate stream. */
    public static function hrSampleSeconds(StreamSet $stream): ?float
    {
        if (! $stream->hasHr()) {
            return null;
        }

        return Num::round(Num::npSum(self::pick($stream->dt, self::hrMask($stream, 30.0))), 1);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Indices of samples with a finite heart rate above `$above` and a duration.
     *
     * @return list<int>
     */
    public static function hrMask(StreamSet $stream, float $above): array
    {
        $idx = [];
        foreach ($stream->hr ?? [] as $i => $hr) {
            if (is_finite($hr) && $stream->dt[$i] > 0 && $hr > $above) {
                $idx[] = $i;
            }
        }

        return $idx;
    }

    /**
     * Indices of moving samples with a duration.
     *
     * @return list<int>
     */
    public static function movingMask(StreamSet $stream): array
    {
        $idx = [];
        foreach ($stream->dt as $i => $d) {
            if ($stream->moving[$i] && $d > 0) {
                $idx[] = $i;
            }
        }

        return $idx;
    }

    /**
     * @param  list<float>  $values
     * @param  list<int>  $idx
     * @return list<float>
     */
    public static function pick(array $values, array $idx): array
    {
        $out = [];
        foreach ($idx as $i) {
            $out[] = $values[$i];
        }

        return $out;
    }

    /**
     * @param  list<float>  $values
     * @return list<float>
     */
    public static function zeroNan(array $values): array
    {
        // np.nan_to_num: NaN to 0, the infinities to the largest finite doubles.
        return array_map(static fn (float $v) => is_nan($v) ? 0.0
            : (is_infinite($v) ? ($v > 0 ? PHP_FLOAT_MAX : -PHP_FLOAT_MAX) : $v), $values);
    }
}
