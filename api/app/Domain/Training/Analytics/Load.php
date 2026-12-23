<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Training load: per-activity stress scores and the
 * CTL/ATL/TSB/ACWR/ramp/monotony/strain curves, plus the band edges and evidence tiers the API
 * ships so no client restates them.
 *
 *   rTSS   pace based, normalised graded pace against threshold pace; preferred for runs.
 *   hrTSS  heart-rate-reserve based; the fallback, and the only option off foot with a strap.
 *   TRIMP  Banister's exponential HR load (sex-specific k), reported alongside, never promoted.
 *   duration  load per hour by sport, the last resort so a gym session is not a rest day.
 *
 * ACWR, ramp, monotony and strain are Tier C: the verdict sentences here state a position and
 * the arithmetic, never a judgement.
 */
final class Load
{
    /** Exponential time constants in days (Banister / TrainingPeaks). */
    public const CTL_DAYS = 42;

    public const ATL_DAYS = 7;

    /** Foster's monotony window. */
    public const MONOTONY_DAYS = 7;

    /** Foster 1998's lines of concern; weak evidence, shipped as numbers, never as verdicts. */
    public const MONOTONY_CONCERN = 2.0;

    public const STRAIN_CONCERN = 6000.0;

    /** ACWR band edges (convention, contested). */
    public const ACWR_LOW = 0.8;

    public const ACWR_SWEET_HI = 1.3;

    public const ACWR_WATCH_HI = 1.5;

    /** TSB band edges (convention). */
    public const TSB_VERY_FRESH = 15;

    public const TSB_FRESH = 5;

    public const TSB_NEUTRAL = -10;

    public const TSB_LOADED = -25;

    /** Load per hour for activities with neither HR nor pace, by sport; `_default` otherwise. */
    public const DURATION_ONLY_LOAD_PER_HOUR = [
        'WeightTraining' => 45.0,
        'Workout' => 45.0,
        'Crossfit' => 60.0,
        'Yoga' => 20.0,
        'Walk' => 20.0,
        'Hike' => 40.0,
        'Ride' => 45.0,
        'Swim' => 60.0,
        'Tennis' => 50.0,
        'TableTennis' => 25.0,
        'AlpineSki' => 25.0,
        'Kayaking' => 35.0,
        'StandUpPaddling' => 30.0,
        '_default' => 40.0,
    ];

    /** Banister's TRIMP coefficient: 1.92 male, 1.67 female (anything else reads as male). */
    public const TRIMP_K = ['M' => 1.92, 'F' => 1.67];

    /** Resting HR assumed when the profile has none. */
    public const DEFAULT_HR_REST = 45.0;

    /** The evidence tier of each load-curve number. */
    public const METRIC_TIERS = [
        'load' => [
            'tier' => 'A', 'label' => 'daily load',
            'note' => "Directly computed from this activity's own pace or heart rate against your own "
                .'threshold. The rawest number here.',
        ],
        'ctl' => [
            'tier' => 'B', 'label' => 'fitness (CTL)',
            'note' => 'A 42-day exponential average of daily load. The shape of the curve is trustworthy; '
                .'the absolute value only means something relative to your own history.',
        ],
        'atl' => [
            'tier' => 'B', 'label' => 'fatigue (ATL)',
            'note' => 'A 7-day exponential average. Same caveat as CTL.',
        ],
        'tsb' => [
            'tier' => 'B', 'label' => 'form (TSB)',
            'note' => 'CTL minus ATL, as of yesterday. A useful freshness proxy, but the numeric bands '
                .'are convention rather than physiology.',
        ],
        'acwr' => [
            'tier' => 'C', 'label' => 'acute:chronic ratio',
            'note' => "The 0.8-1.3 'sweet spot' comes from work that has since been substantially "
                .'criticised - for the coupling of numerator and denominator, for arbitrary window '
                .'choices, and for weak predictive value. Read it as a description of how sharply your '
                .'load changed, not as an injury forecast.',
        ],
        'ramp_pct' => [
            'tier' => 'C', 'label' => 'ramp rate',
            'note' => 'Rolling 7 days against the 7 before. Very noisy around rest weeks and tapers, '
                .'where a large negative number is the plan working rather than a problem.',
        ],
        'monotony' => [
            'tier' => 'C', 'label' => 'monotony',
            'note' => "Foster's mean-over-SD of daily load. Proposed on a small cohort with 2.0 as a line "
                .'of concern. Treat it as a prompt to look at whether your easy days are actually easy.',
        ],
        'strain' => [
            'tier' => 'C', 'label' => 'strain',
            'note' => 'Weekly load multiplied by monotony. Inherits every caveat monotony has, and '
                .'compounds them.',
        ],
    ];

    // ------------------------------------------------------------------ per activity

    /** Banister TRIMP integrated per sample (needs a minute of samples above resting HR). */
    public static function trimp(StreamSet $stream, float $hrRest, float $hrMax, ?string $sex): ?float
    {
        if (! $stream->hasHr() || $hrMax <= $hrRest) {
            return null;
        }
        $idx = Streams::hrMask($stream, $hrRest);
        $dt = Streams::pick($stream->dt, $idx);
        if (Num::npSum($dt) < 60) {
            return null;
        }
        $k = self::trimpK($sex);
        $terms = [];
        foreach ($idx as $n => $i) {
            $reserve = min(max(($stream->hr[$i] - $hrRest) / ($hrMax - $hrRest), 0.0), 1.2);
            $minutes = $dt[$n] / 60.0;
            $terms[] = $minutes * $reserve * 0.64 * exp($k * $reserve);
        }

        return Num::round(Num::npSum($terms), 1);
    }

    public static function trimpK(?string $sex): float
    {
        $letter = mb_substr(mb_strtoupper($sex !== null && $sex !== '' ? $sex : 'M'), 0, 1);

        return self::TRIMP_K[$letter] ?? 1.92;
    }

    /**
     * hrTSS and its intensity factor, from heart-rate reserve relative to threshold reserve.
     *
     * @return array{0: ?float, 1: ?float} [hrTSS, IF]
     */
    public static function hrtss(StreamSet $stream, float $hrRest, float $hrMax, ?float $hrThreshold): array
    {
        if (! $stream->hasHr() || $hrMax <= $hrRest || ! $hrThreshold) {
            return [null, null];
        }
        $thresholdReserve = ($hrThreshold - $hrRest) / ($hrMax - $hrRest);
        if ($thresholdReserve <= 0) {
            return [null, null];
        }
        $idx = Streams::hrMask($stream, 30.0);
        $dt = Streams::pick($stream->dt, $idx);
        $seconds = Num::npSum($dt);
        if ($seconds < 60) {
            return [null, null];
        }
        $meanHr = Num::npAverage(Streams::pick($stream->hr, $idx), $dt);
        $reserve = ($meanHr - $hrRest) / ($hrMax - $hrRest);
        $intensity = max(0.0, $reserve / $thresholdReserve);

        return [Num::round($seconds / 3600.0 * $intensity ** 2 * 100.0, 1), Num::round($intensity, 3)];
    }

    /**
     * rTSS and its intensity factor, from NGP against threshold pace (needs 5 moving minutes).
     *
     * @return array{0: ?float, 1: ?float} [rTSS, IF]
     */
    public static function rtss(StreamSet $stream, ?float $thresholdSPerKm): array
    {
        if (! $thresholdSPerKm) {
            return [null, null];
        }
        $ngp = Streams::normalizedGradedSpeed($stream);
        if (! $ngp) {
            return [null, null];
        }
        $thresholdSpeed = 1000.0 / $thresholdSPerKm;
        if ($thresholdSpeed <= 0) {
            return [null, null];
        }
        $intensity = $ngp / $thresholdSpeed;
        $moving = [];
        foreach ($stream->dt as $i => $d) {
            if ($stream->moving[$i]) {
                $moving[] = $d;
            }
        }
        $seconds = Num::npSum($moving);
        if ($seconds < 300) {
            return [null, null];
        }

        return [Num::round($seconds / 3600.0 * $intensity ** 2 * 100.0, 1), Num::round($intensity, 3)];
    }

    /** Load from duration alone, by sport family; null without a moving time. */
    public static function durationOnlyLoad(string $sportType, int|float|null $movingTimeS): ?float
    {
        if (! $movingTimeS) {
            return null;
        }
        $perHour = self::DURATION_ONLY_LOAD_PER_HOUR[$sportType] ?? self::DURATION_ONLY_LOAD_PER_HOUR['_default'];

        return Num::round($movingTimeS / 3600.0 * $perHour, 1);
    }

    /**
     * Every flavour the data allows, and the promoted one: rTSS for runs, else hrTSS, else
     * duration. `$isRun` is the caller's "a run with distance" (ActivityMetrics passes
     * Sports::isRun AND distance >= 500 m).
     */
    public static function compute(
        ?StreamSet $stream,
        TrainingProfile $profile,
        string $sportType,
        int|float|null $movingTimeS,
        bool $isRun,
    ): LoadResult {
        $result = new LoadResult;
        $hrMax = $profile->hrMax;
        $hrRest = $profile->hrRest ?: self::DEFAULT_HR_REST;
        $hrThr = $profile->hrThreshold;
        $thrPace = $profile->thresholdPaceSPerKm;
        $hrIf = null;
        $runIf = null;

        if ($stream !== null) {
            if ($hrMax) {
                $result->trimp = self::trimp($stream, $hrRest, $hrMax, $profile->sex);
                if ($hrThr) {
                    [$result->hrtss, $hrIf] = self::hrtss($stream, $hrRest, $hrMax, $hrThr);
                }
            }
            if ($isRun && $thrPace) {
                [$result->rtss, $runIf] = self::rtss($stream, $thrPace);
            }
        }

        if ($result->rtss !== null) {
            $result->load = $result->rtss;
            $result->loadSource = 'rtss';
            $result->intensityFactor = $runIf;
        } elseif ($result->hrtss !== null) {
            $result->load = $result->hrtss;
            $result->loadSource = 'hrtss';
            $result->intensityFactor = $hrIf;
        } else {
            $fallback = self::durationOnlyLoad($sportType, $movingTimeS);
            if ($fallback !== null) {
                $result->load = $fallback;
                $result->loadSource = 'duration';
            }
        }

        return $result;
    }

    // ------------------------------------------------------------------ curves

    /**
     * Foster's monotony (mean / population SD) and strain (sum x monotony) over a daily-load
     * window. Rest days are zeros and stay in; no variation at all has no monotony.
     *
     * @param  list<float>  $window
     * @return array{0: ?float, 1: ?float} [monotony, strain]
     */
    public static function monotonyStrain(array $window): array
    {
        $n = count($window);
        if ($n < self::MONOTONY_DAYS) {
            return [null, null];
        }
        $total = Num::pySum($window);
        $mean = $total / $n;
        if ($mean <= 0) {
            return [null, null];
        }
        $sd = Num::npStd(array_map('floatval', $window));
        if ($sd <= 0) {
            return [null, null];
        }
        $monotony = $mean / $sd;

        return [Num::round($monotony, 2), Num::round($total * $monotony, 0)];
    }

    public static function monotonyVerdict(?float $monotony): string
    {
        if ($monotony === null) {
            return 'not enough variation to say';
        }
        if ($monotony < 1.5) {
            return 'well varied';
        }
        if ($monotony < self::MONOTONY_CONCERN) {
            return 'moderately samey';
        }

        return 'very samey - little hard/easy separation';
    }

    /**
     * Walk every calendar day from `$start` to `$end` (rest days included) building
     * load/CTL/ATL/TSB/ACWR/ramp/monotony/strain. TSB is yesterday's CTL - ATL. A day missing
     * from `$daily` is a zero-load day here - these curves exist to show a gap.
     *
     * @param  array<string, float|int|null>  $daily  local date (Y-m-d) => summed load
     * @return list<array{local_date: string, load: float, ctl: float, atl: float, tsb: float, acwr: ?float, ramp_pct: ?float, monotony: ?float, strain: ?float}>
     */
    public static function buildCurves(array $daily, string $start, string $end): array
    {
        $rows = [];
        $ctl = 0.0;
        $atl = 0.0;
        $history = [];
        $day = self::date($start);
        $last = self::date($end);
        while ($day <= $last) {
            $key = $day->format('Y-m-d');
            $load = (float) ($daily[$key] ?? 0.0);
            $tsb = $ctl - $atl;
            $ctl += ($load - $ctl) / self::CTL_DAYS;
            $atl += ($load - $atl) / self::ATL_DAYS;
            $history[] = $load;
            $len = count($history);

            $acute = Num::pySum(array_slice($history, -7));
            $chronic28 = Num::pySum(array_slice($history, -28));
            $chronicWeekly = $len >= 28 ? $chronic28 / 4.0 : null;
            $acwr = $chronicWeekly && $chronicWeekly > 0 ? Num::round($acute / $chronicWeekly, 2) : null;
            $prevWeek = $len >= 14 ? Num::pySum(array_slice($history, -14, 7)) : null;
            $ramp = $prevWeek && $prevWeek > 0 ? Num::round(($acute / $prevWeek - 1.0) * 100.0, 1) : null;
            [$monotony, $strain] = self::monotonyStrain(array_slice($history, -self::MONOTONY_DAYS));

            $rows[] = [
                'local_date' => $key,
                'load' => Num::round($load, 1),
                'ctl' => Num::round($ctl, 1),
                'atl' => Num::round($atl, 1),
                'tsb' => Num::round($tsb, 1),
                'acwr' => $acwr,
                'ramp_pct' => $ramp,
                'monotony' => $monotony,
                'strain' => $strain,
            ];
            $day = $day->modify('+1 day');
        }

        return $rows;
    }

    /**
     * Summed load per local date from activity rows ({local_date, load, deleted_at?}); a row with
     * no load counts as 0 for its day (SUM(COALESCE(load, 0))), a deleted row not at all.
     *
     * @param  iterable<array{local_date: string, load: float|int|null, deleted_at?: ?string}>  $rows
     * @return array<string, float> sorted by date
     */
    public static function dailyLoads(iterable $rows): array
    {
        $parts = [];
        foreach ($rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) {
                continue;
            }
            $parts[(string) $row['local_date']][] = (float) ($row['load'] ?? 0.0);
        }
        ksort($parts, SORT_STRING);

        return array_map(static fn (array $loads) => Num::pySum($loads), $parts);
    }

    /**
     * The whole daily_load table from activity rows: first activity day to max(last day, today).
     *
     * @param  iterable<array{local_date: string, load: float|int|null, deleted_at?: ?string}>  $rows
     * @return list<array<string, mixed>>
     */
    public static function rebuildCurves(iterable $rows, string $today): array
    {
        $daily = self::dailyLoads($rows);
        if ($daily === []) {
            return [];
        }
        $dates = array_keys($daily);
        $start = $dates[0];
        $last = $dates[count($dates) - 1];

        return self::buildCurves($daily, $start, max($last, $today));
    }

    // ------------------------------------------------------------------ positions, never verdicts

    /** Where an ACWR sits against the conventional bands, as arithmetic; the same sentence shape in every band. */
    public static function acwrVerdict(?float $acwr): string
    {
        if ($acwr === null) {
            return 'not enough history';
        }
        $low = self::g(self::ACWR_LOW);
        $sweet = self::g(self::ACWR_SWEET_HI);
        $watch = self::g(self::ACWR_WATCH_HI);
        if ($acwr < self::ACWR_LOW) {
            return "below {$low}x your 28-day average week";
        }
        if ($acwr <= self::ACWR_SWEET_HI) {
            return "{$low}-{$sweet}x your 28-day average week";
        }
        if ($acwr <= self::ACWR_WATCH_HI) {
            return "{$sweet}-{$watch}x your 28-day average week";
        }

        return "above {$watch}x your 28-day average week";
    }

    public static function tsbVerdict(?float $tsb): string
    {
        if ($tsb === null) {
            return 'unknown';
        }
        if ($tsb > self::TSB_VERY_FRESH) {
            return 'very fresh (or undertrained)';
        }
        if ($tsb > self::TSB_FRESH) {
            return 'fresh - race ready';
        }
        if ($tsb > self::TSB_NEUTRAL) {
            return 'neutral';
        }
        if ($tsb > self::TSB_LOADED) {
            return 'loaded - normal in a build block';
        }

        return 'deeply fatigued';
    }

    /**
     * Every band edge and time constant a consumer needs (fresh array each call).
     *
     * @return array<string, mixed>
     */
    public static function thresholds(): array
    {
        return [
            'acwr' => ['low' => self::ACWR_LOW, 'sweet_hi' => self::ACWR_SWEET_HI, 'watch_hi' => self::ACWR_WATCH_HI],
            'tsb' => [
                'very_fresh' => self::TSB_VERY_FRESH,
                'fresh' => self::TSB_FRESH,
                'neutral' => self::TSB_NEUTRAL,
                'loaded' => self::TSB_LOADED,
            ],
            'monotony' => ['concern' => self::MONOTONY_CONCERN],
            'strain' => ['concern' => self::STRAIN_CONCERN],
            'ctl_days' => self::CTL_DAYS,
            'atl_days' => self::ATL_DAYS,
        ];
    }

    /**
     * The tier registry and the thresholds, for any payload that ships a load number or verdict.
     *
     * @return array{metrics: array<string, array<string, string>>, thresholds: array<string, mixed>}
     */
    public static function evidence(): array
    {
        return ['metrics' => self::METRIC_TIERS, 'thresholds' => self::thresholds()];
    }

    /**
     * The conventional TSB band a value sits in, as a key and its two edges (null at an open end).
     *
     * @return array{key: string, low: ?int, high: ?int}|null
     */
    public static function tsbBand(?float $tsb): ?array
    {
        if ($tsb === null) {
            return null;
        }
        if ($tsb > self::TSB_VERY_FRESH) {
            return ['key' => 'very_fresh', 'low' => self::TSB_VERY_FRESH, 'high' => null];
        }
        if ($tsb > self::TSB_FRESH) {
            return ['key' => 'fresh', 'low' => self::TSB_FRESH, 'high' => self::TSB_VERY_FRESH];
        }
        if ($tsb > self::TSB_NEUTRAL) {
            return ['key' => 'neutral', 'low' => self::TSB_NEUTRAL, 'high' => self::TSB_FRESH];
        }
        if ($tsb > self::TSB_LOADED) {
            return ['key' => 'loaded', 'low' => self::TSB_LOADED, 'high' => self::TSB_NEUTRAL];
        }

        return ['key' => 'deep', 'low' => null, 'high' => self::TSB_LOADED];
    }

    /** tsbBand() as one English sentence: position and arithmetic, no verdict. */
    public static function tsbPosition(?float $tsb): string
    {
        $band = self::tsbBand($tsb);
        if ($band === null || $tsb === null) {
            return 'not enough history';
        }
        if ($band['low'] === null) {
            $where = 'below '.sprintf('%+g', $band['high']);
        } elseif ($band['high'] === null) {
            $where = 'above '.sprintf('%+g', $band['low']);
        } else {
            $where = 'between '.sprintf('%+g', $band['low']).' and '.sprintf('%+g', $band['high']);
        }
        $side = $tsb > 0 ? 'fitness above fatigue' : ($tsb < 0 ? 'fatigue above fitness' : 'fitness equals fatigue');

        return "{$where}: {$side}, as of yesterday";
    }

    /**
     * CTL on the last row minus CTL `$days` rows earlier (points of fitness), or null.
     *
     * @param  list<array<string, mixed>>  $daily
     */
    public static function ctlChange(array $daily, int $days): ?float
    {
        $n = count($daily);
        if ($n <= $days) {
            return null;
        }
        $now = $daily[$n - 1]['ctl'] ?? null;
        $then = $daily[$n - 1 - $days]['ctl'] ?? null;
        if ($now === null || $then === null) {
            return null;
        }

        return Num::round((float) $now - (float) $then, 1);
    }

    private static function g(float $x): string
    {
        return sprintf('%g', $x);
    }

    private static function date(string $value): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), new DateTimeZone('UTC'));
        if ($d === false) {
            throw new \InvalidArgumentException("Not a date: {$value}");
        }

        return $d;
    }
}
