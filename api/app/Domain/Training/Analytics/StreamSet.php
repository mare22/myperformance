<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * One activity's streams, aligned sample by sample.
 *
 * Every channel is a list of `$n` floats with NAN where the sample is missing; a channel that
 * was not recorded at all is null. `dt` is the duration each sample stands for: the interval
 * that ends at it, so the first sample carries none, and a gap longer than MAX_SAMPLE_GAP_S
 * (a pause or a dropout) carries none either.
 */
final class StreamSet
{
    /**
     * @param  list<float>  $time  elapsed seconds since the start
     * @param  list<float>  $dt  seconds attributable to each sample
     * @param  list<float>|null  $distance  cumulative metres
     * @param  list<float>|null  $hr  bpm
     * @param  list<float>|null  $altitude  metres
     * @param  list<float>|null  $velocity  m/s
     * @param  list<float>|null  $grade  percent
     * @param  list<bool>  $moving
     */
    public function __construct(
        public readonly int $n,
        public readonly array $time,
        public readonly array $dt,
        public readonly ?array $distance,
        public readonly ?array $hr,
        public readonly ?array $altitude,
        public readonly ?array $velocity,
        public readonly ?array $grade,
        public readonly array $moving,
    ) {}

    public function hasHr(): bool
    {
        return self::anyFinite($this->hr);
    }

    public function hasVelocity(): bool
    {
        return self::anyFinite($this->velocity);
    }

    public function hasAltitude(): bool
    {
        return self::anyFinite($this->altitude);
    }

    public function movingTimeS(): float
    {
        $sel = [];
        foreach ($this->dt as $i => $d) {
            if ($this->moving[$i]) {
                $sel[] = $d;
            }
        }

        return Num::npSum($sel);
    }

    /** @param list<float>|null $values */
    private static function anyFinite(?array $values): bool
    {
        if ($values === null) {
            return false;
        }
        foreach ($values as $v) {
            if (is_finite($v)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strava's flattened streams ({type: values}) into an aligned StreamSet, or null when there
     * is no time stream or fewer than two samples.
     *
     * @param  array<string, mixed>|null  $raw
     */
    public static function build(?array $raw): ?self
    {
        if (! $raw) {
            return null;
        }
        $timeRaw = $raw['time'] ?? null;
        if (! is_array($timeRaw) || $timeRaw === []) {
            return null;
        }
        $time = array_map(static fn ($t) => (float) $t, array_values($timeRaw));
        $n = count($time);
        if ($n < 2) {
            return null;
        }

        $dt = [0.0];
        for ($i = 1; $i < $n; $i++) {
            $d = $time[$i] - $time[$i - 1];
            $dt[] = ($d < 0 || $d > Streams::MAX_SAMPLE_GAP_S) ? 0.0 : $d;
        }

        $distance = self::channel($raw['distance'] ?? null, $n);
        $velocity = self::channel($raw['velocity_smooth'] ?? null, $n);
        $altitude = self::channel($raw['altitude'] ?? null, $n);
        $grade = self::channel($raw['grade_smooth'] ?? null, $n);
        $hr = self::channel($raw['heartrate'] ?? null, $n);

        // Treadmill / indoor activities often lack velocity but have distance.
        if ($velocity === null && $distance !== null) {
            $velocity = [];
            for ($i = 0; $i < $n; $i++) {
                $step = $i === 0 ? $distance[0] - $distance[0] : $distance[$i] - $distance[$i - 1];
                $v = $dt[$i] > 0 ? $step / $dt[$i] : 0.0;
                $velocity[] = is_finite($v) ? $v : NAN;
            }
        }

        // Grade is nice-to-have from Strava; derive it when absent.
        if ($grade === null && $altitude !== null && $distance !== null) {
            $grade = [];
            for ($i = 0; $i < $n; $i++) {
                $dAlt = $i === 0 ? $altitude[0] - $altitude[0] : $altitude[$i] - $altitude[$i - 1];
                $dDist = $i === 0 ? $distance[0] - $distance[0] : $distance[$i] - $distance[$i - 1];
                $g = $dDist > 0.5 ? $dAlt / $dDist * 100.0 : 0.0;
                $grade[] = is_finite($g) ? $g : 0.0;
            }
        }

        $movingRaw = $raw['moving'] ?? null;
        if (is_array($movingRaw) && $movingRaw !== []) {
            $moving = [];
            foreach (array_values($movingRaw) as $i => $m) {
                if ($i >= $n) {
                    break;
                }
                $moving[] = (bool) $m;
            }
            while (count($moving) < $n) {
                $moving[] = true;
            }
        } elseif ($velocity !== null) {
            $moving = array_map(static fn (float $v) => (is_nan($v) ? 0.0 : $v) > 0.3, $velocity);
        } else {
            $moving = array_fill(0, $n, true);
        }

        return new self($n, $time, $dt, $distance, $hr, $altitude, $velocity, $grade, $moving);
    }

    /**
     * One channel padded with NAN (or cut) to the time stream's length; null when absent or empty.
     *
     * @return list<float>|null
     */
    private static function channel(mixed $values, int $length): ?array
    {
        if (! is_array($values) || $values === []) {
            return null;
        }
        $out = [];
        foreach (array_values($values) as $i => $v) {
            if ($i >= $length) {
                break;
            }
            $out[] = $v === null ? NAN : (float) $v;
        }
        while (count($out) < $length) {
            $out[] = NAN;
        }

        return $out;
    }
}
