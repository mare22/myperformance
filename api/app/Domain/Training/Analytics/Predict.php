<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Personal bests and race predictions, from rows passed in (no
 * database reads here). Every number is a model, not a measurement, and
 * says which model it came from:
 *
 *   Riegel           t2 = t1 * (d2/d1)^k, k stepping up with distance (1.06 to 1.20).
 *   Critical speed   d = CS*t + D' through two efforts of 2.5-30 minutes; up to 25 km only.
 *   Threshold pace   a fraction of threshold speed sustainable over the flat-equivalent distance.
 *   Flat-equivalent  climbing priced as extra flat kilometres (7 km per 1000 m up, 1.5 per 1000 m down).
 *
 * Efforts that do not look raced (peak HR under 95 % of max, or averaging under threshold - 3
 * when the effort is the whole session) are flagged; when none looks raced, the consensus uses
 * the threshold-pace model only.
 */
final class Predict
{
    public const MODEL_CAVEAT = 'models, not measurements: Riegel over-predicts on technical terrain and '
        .'under-predicts when you are well fuelled and rested';

    /** Strava's best-effort names and their distances in metres. */
    public const EFFORT_DISTANCES = [
        '400m' => 400, '1/2 mile' => 805, '1k' => 1000, '1 mile' => 1609,
        '2 mile' => 3219, '5k' => 5000, '10k' => 10000, '15k' => 15000,
        '10 mile' => 16093, '20k' => 20000, 'Half-Marathon' => 21097,
        '30k' => 30000, 'Marathon' => 42195, '50k' => 50000,
    ];

    /** Riegel exponent by distance (metres, inclusive upper limit => k). */
    public const RIEGEL_BREAKPOINTS = [
        [21_097, 1.06],
        [42_195, 1.08],
        [60_000, 1.12],
        [110_000, 1.16],
        [170_000, 1.20],
    ];

    public const FLAT_KM_PER_1000M_GAIN = 7.0;

    public const FLAT_KM_PER_1000M_LOSS = 1.5;

    /** Fraction of threshold speed sustainable over a flat-equivalent distance (metres). */
    public const THRESHOLD_SPEED_CURVE = [
        [1_500, 1.10],
        [3_000, 1.06],
        [5_000, 1.04],
        [10_000, 1.00],
        [15_000, 0.98],
        [21_097, 0.96],
        [30_000, 0.93],
        [42_195, 0.91],
        [50_000, 0.84],
        [80_000, 0.78],
        [100_000, 0.75],
        [160_000, 0.68],
    ];

    /** How far specific preparation moves the threshold curve either way. */
    public const PREPARATION_SPREAD = 0.04;

    public const MAXIMAL_PEAK_HR_RATIO = 0.95;

    public const EFFORT_IS_THE_ACTIVITY_SHARE = 0.7;

    public const MAXIMAL_AVG_HR_TOLERANCE = 3.0;

    /** Efforts shorter than this are not extrapolated to a race. */
    public const MIN_EFFORT_M = 3000;

    /** Critical speed predicts only up to this flat-equivalent distance. */
    public const CRITICAL_SPEED_MAX_M = 25000;

    public const BACKYARD_NOT_PREDICTABLE = 'last-man-standing: no distance model applies';

    public const NO_DISTANCE_NOT_PREDICTABLE = 'no distance on file: nothing to extrapolate to';

    /** The columns a personal-best row carries, in order. */
    private const BEST_KEYS = [
        'name', 'distance_m', 'elapsed_time_s', 'activity_id', 'local_date', 'activity_name', 'sport_type',
        'total_elevation_gain_m', 'activity_distance_m', 'average_heartrate', 'max_heartrate',
    ];

    public static function riegelExponent(float $distanceM): float
    {
        foreach (self::RIEGEL_BREAKPOINTS as [$limit, $exponent]) {
            if ($distanceM <= $limit) {
                return $exponent;
            }
        }

        return self::RIEGEL_BREAKPOINTS[count(self::RIEGEL_BREAKPOINTS) - 1][1];
    }

    public static function riegel(float $knownSeconds, float $knownM, float $targetM): float
    {
        $exponent = self::riegelExponent(max($knownM, $targetM));

        return $knownSeconds * ($targetM / $knownM) ** $exponent;
    }

    /** Log-linear interpolation across THRESHOLD_SPEED_CURVE, flat beyond its ends. */
    public static function thresholdSpeedFraction(float $flatM): float
    {
        $points = self::THRESHOLD_SPEED_CURVE;
        $last = count($points) - 1;
        if ($flatM <= $points[0][0]) {
            return $points[0][1];
        }
        if ($flatM >= $points[$last][0]) {
            return $points[$last][1];
        }
        for ($i = 0; $i < $last; $i++) {
            [$d0, $f0] = $points[$i];
            [$d1, $f1] = $points[$i + 1];
            if ($d0 <= $flatM && $flatM <= $d1) {
                $span = log($d1) - log($d0);
                $t = $span == 0 ? 0.0 : (log($flatM) - log($d0)) / $span;

                return $f0 + $t * ($f1 - $f0);
            }
        }

        return $points[$last][1];
    }

    /**
     * A prediction from threshold pace rather than from a past performance, with a range for
     * how prepared the athlete is; null without a threshold pace or a distance.
     *
     * @return array<string, mixed>|null
     */
    public static function thresholdEstimate(?float $thresholdSPerKm, float $flatM): ?array
    {
        if (! $thresholdSPerKm || $thresholdSPerKm <= 0 || $flatM <= 0) {
            return null;
        }
        $thresholdSpeed = 1000.0 / $thresholdSPerKm;
        $fraction = self::thresholdSpeedFraction($flatM);
        $central = $flatM / ($thresholdSpeed * $fraction);
        $fast = $flatM / ($thresholdSpeed * $fraction * (1 + self::PREPARATION_SPREAD));
        $slow = $flatM / ($thresholdSpeed * $fraction * (1 - self::PREPARATION_SPREAD));
        $whole = (int) $thresholdSPerKm;

        return [
            'model' => 'threshold_pace',
            'from' => sprintf('threshold %d:%02d/km', intdiv($whole, 60), $whole % 60),
            'predicted_s' => Num::round($central, 0),
            'fast_s' => Num::round($fast, 0),
            'slow_s' => Num::round($slow, 0),
            'threshold_speed_fraction' => Num::round($fraction, 3),
            'note' => 'well-prepared end is the fast bound; base-only fitness the slow one',
        ];
    }

    /**
     * Fastest effort per named distance, optionally since a date.
     * `$rows` are best efforts joined with their activity: name, distance_m, elapsed_time_s,
     * activity_id, local_date, activity_name, sport_type, total_elevation_gain_m,
     * activity_distance_m, average_heartrate, max_heartrate, and deleted_at (a deleted activity
     * is left out, as is a zero time). Pass them in storage order: ties keep it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>> sorted by distance, each with pace_s_per_km
     */
    public static function personalBests(array $rows, ?string $since = null, int $limitPerEffort = 1): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) {
                continue;
            }
            if ($since !== null && (string) $row['local_date'] < $since) {
                continue;
            }
            if (! (($row['elapsed_time_s'] ?? null) !== null && $row['elapsed_time_s'] > 0)) {
                continue;
            }
            $kept[] = $row;
        }
        usort($kept, static fn (array $a, array $b) => strcmp((string) $a['name'], (string) $b['name'])
            ?: ($a['elapsed_time_s'] <=> $b['elapsed_time_s']));

        $best = [];
        foreach ($kept as $row) {
            $name = (string) $row['name'];
            if (count($best[$name] ?? []) < $limitPerEffort) {
                $entry = [];
                foreach (self::BEST_KEYS as $key) {
                    $entry[$key] = $row[$key] ?? null;
                }
                $entry['pace_s_per_km'] = $row['elapsed_time_s'] / ($row['distance_m'] / 1000);
                $best[$name][] = $entry;
            }
        }
        $flat = array_merge(...array_values($best ?: [[]]));
        usort($flat, static fn (array $a, array $b) => $a['distance_m'] <=> $b['distance_m']);

        return $flat;
    }

    /**
     * Fit d = CS*t + D' through the shortest and the longest effort of 150-1800 s.
     *
     * @param  list<array<string, mixed>>  $bests
     * @return array{cs_m_per_s: float, cs_pace_s_per_km: float, d_prime_m: float, from: string}|null
     */
    public static function criticalSpeed(array $bests): ?array
    {
        $usable = array_values(array_filter($bests,
            static fn (array $b) => $b['elapsed_time_s'] >= 150 && $b['elapsed_time_s'] <= 1800));
        if (count($usable) < 2) {
            return null;
        }
        $short = $usable[0];
        $long = $usable[0];
        foreach ($usable as $b) {
            if ($b['elapsed_time_s'] < $short['elapsed_time_s']) {
                $short = $b;
            }
            if ($b['elapsed_time_s'] > $long['elapsed_time_s']) {
                $long = $b;
            }
        }
        $dt = $long['elapsed_time_s'] - $short['elapsed_time_s'];
        if ($dt <= 0) {
            return null;
        }
        $cs = ($long['distance_m'] - $short['distance_m']) / $dt;
        $dPrime = $short['distance_m'] - $cs * $short['elapsed_time_s'];
        if ($cs <= 0) {
            return null;
        }

        return [
            'cs_m_per_s' => Num::round($cs, 3),
            'cs_pace_s_per_km' => Num::round(1000.0 / $cs, 1),
            'd_prime_m' => Num::round($dPrime, 1),
            'from' => "{$short['name']} + {$long['name']}",
        ];
    }

    /** Distance a road race would have to be to cost the same as this course, in metres. */
    public static function flatEquivalentM(float $distanceKm, float $gainM = 0.0, ?float $lossM = null): float
    {
        $loss = $lossM ?? $gainM;
        $extraKm = $gainM / 1000.0 * self::FLAT_KM_PER_1000M_GAIN + $loss / 1000.0 * self::FLAT_KM_PER_1000M_LOSS;

        return ($distanceKm + $extraKm) * 1000.0;
    }

    /**
     * How much history has best efforts in it:
     * best efforts exist only for activities whose detail was fetched.
     *
     * @return array{enriched_activities: int, total_activities: int, pending: int, earliest_effort_date: ?string, covered_days: ?int, complete: bool}
     */
    public static function coverage(int $enriched, int $total, ?string $earliestDate, string $today): array
    {
        $days = null;
        if ($earliestDate) {
            $days = (int) self::date($earliestDate)->diff(self::date($today))->format('%r%a') + 1;
        }

        return [
            'enriched_activities' => $enriched,
            'total_activities' => $total,
            'pending' => $total - $enriched,
            'earliest_effort_date' => $earliestDate,
            'covered_days' => $days,
            'complete' => $total === $enriched,
        ];
    }

    /** @param array<string, mixed> $race */
    public static function notPredictableReason(array $race): ?string
    {
        if (strtolower((string) ($race['format'] ?? '')) === 'backyard') {
            return self::BACKYARD_NOT_PREDICTABLE;
        }
        if (! Num::truthy($race['distance_km'] ?? null)) {
            return self::NO_DISTANCE_NOT_PREDICTABLE;
        }

        return null;
    }

    /** @param array<string, mixed> $race */
    public static function isPredictable(array $race): bool
    {
        return self::notPredictableReason($race) === null;
    }

    /**
     * Predict a race from best efforts, terrain priced in.
     *
     * `$effortRows` are all the athlete's best-effort rows (see personalBests); the recent pool
     * is the last `$formDays` before `$today`, falling back to all time. `$race` (from the race
     * list) refuses a format with no predictable finish: the payload keeps its shape, empty.
     * `$coverage` is coverage()'s answer, passed through.
     *
     * @param  list<array<string, mixed>>  $effortRows
     * @param  array<string, mixed>|null  $race
     * @param  array<string, mixed>  $coverage
     * @return array<string, mixed>
     */
    public static function predict(
        array $effortRows,
        string $today,
        float $distanceKm,
        float $gainM,
        ?float $lossM,
        TrainingProfile $profile,
        array $coverage,
        int $formDays = 180,
        ?array $race = null,
    ): array {
        $target = [
            'distance_km' => $distanceKm,
            'gain_m' => $gainM,
            'loss_m' => $lossM ?? $gainM,
        ];
        if ($race !== null && ! self::isPredictable($race)) {
            return [
                'predictable' => false,
                'not_predictable_reason' => self::notPredictableReason($race),
                'race_id' => $race['id'] ?? null,
                'basis' => [],
                'basis_note' => null,
                'submaximal_inputs_only' => false,
                'coverage' => $coverage,
                'target' => $target + [
                    'flat_equivalent_km' => Num::round(self::flatEquivalentM($distanceKm, $gainM, $lossM) / 1000, 1),
                ],
                'form_window_days' => $formDays,
                'used_recent_form' => false,
                'estimates' => [],
                'consensus_s' => null,
                'range_s' => null,
                'full_range_s' => null,
                'target_pace_s_per_km' => null,
                'target_gap_s_per_km' => null,
                'critical_speed' => null,
                'reference_efforts' => [],
                'pacing_plan' => null,
                'model_caveat' => null,
            ];
        }

        $since = self::date($today)->modify("-{$formDays} days")->format('Y-m-d');
        $recent = self::personalBests($effortRows, $since);
        $pool = $recent ?: self::personalBests($effortRows);
        $targetFlatM = self::flatEquivalentM($distanceKm, $gainM, $lossM);

        $hrMax = $profile->hrMax;
        $hrThreshold = $profile->hrThreshold;

        $estimates = [];
        foreach ($pool as $effort) {
            if ($effort['distance_m'] < self::MIN_EFFORT_M) {
                continue;
            }
            $seconds = self::riegel((float) $effort['elapsed_time_s'], (float) $effort['distance_m'], $targetFlatM);
            $peakHr = $effort['max_heartrate'] ?? null;
            $avgHr = $effort['average_heartrate'] ?? null;
            $ceiling = $hrMax ? $hrMax * self::MAXIMAL_PEAK_HR_RATIO : ($hrThreshold ?: null);
            $activityM = $effort['activity_distance_m'] ?: 0;
            $share = $activityM ? $effort['distance_m'] / $activityM : 0.0;

            $submaximal = $ceiling && $peakHr && $peakHr < $ceiling;
            if (! $submaximal && $share >= self::EFFORT_IS_THE_ACTIVITY_SHARE && $avgHr && $hrThreshold
                && $avgHr < $hrThreshold - self::MAXIMAL_AVG_HR_TOLERANCE) {
                $submaximal = true;
            }
            $estimates[] = [
                'model' => 'riegel',
                'from' => $effort['name'],
                'from_time_s' => $effort['elapsed_time_s'],
                'from_date' => $effort['local_date'],
                'exponent' => self::riegelExponent(max((float) $effort['distance_m'], $targetFlatM)),
                'predicted_s' => Num::round($seconds, 0),
                'input_avg_hr' => $avgHr,
                'input_max_hr' => $peakHr,
                'effort_share_of_activity' => Num::round((float) $share, 2),
                'likely_submaximal' => (bool) $submaximal,
            ];
        }

        $cs = self::criticalSpeed($pool);
        if ($cs && $targetFlatM <= self::CRITICAL_SPEED_MAX_M) {
            $seconds = ($targetFlatM - $cs['d_prime_m']) / $cs['cs_m_per_s'];
            if ($seconds > 0) {
                $estimates[] = [
                    'model' => 'critical_speed',
                    'from' => $cs['from'],
                    'predicted_s' => Num::round($seconds, 0),
                    'cs_pace_s_per_km' => $cs['cs_pace_s_per_km'],
                ];
            }
        }

        $thresholdModel = self::thresholdEstimate($profile->thresholdPaceSPerKm ?? 0.0, $targetFlatM);
        if ($thresholdModel) {
            $estimates[] = $thresholdModel;
        }

        $maximal = array_values(array_filter($estimates,
            static fn (array $e) => $e['model'] === 'riegel' && ! $e['likely_submaximal']));
        $submaximalOnly = $estimates !== [] && $maximal === [];
        if ($submaximalOnly && $thresholdModel) {
            $basis = [$thresholdModel];
            $peak = $hrMax ? (string) Num::roundInt($hrMax * self::MAXIMAL_PEAK_HR_RATIO) : '?';
            $avg = $hrThreshold ? (string) Num::roundInt($hrThreshold - self::MAXIMAL_AVG_HR_TOLERANCE) : '?';
            $pct = (int) (self::MAXIMAL_PEAK_HR_RATIO * 100);
            $basisNote = "none of these efforts looks raced: a maximal effort peaks above {$peak} bpm "
                ."({$pct}% of max HR) and, when the effort is the whole session, averages at least {$avg} bpm. "
                .'Every Riegel estimate below is therefore pessimistic by whatever was left '
                .'in the tank, so the consensus uses the threshold-pace model only.';
        } else {
            $basis = array_merge($maximal, $thresholdModel ? [$thresholdModel] : []);
            $basisNote = null;
        }
        if ($basis === []) {
            $basis = $estimates;
        }

        $times = array_map(static fn (array $e) => $e['predicted_s'], $basis);
        $consensus = $times ? Num::round(Num::pySum($times) / count($times), 0) : null;
        $allTimes = array_map(static fn (array $e) => $e['predicted_s'], $estimates);
        $sorted = $estimates;
        usort($sorted, static fn (array $a, array $b) => $a['predicted_s'] <=> $b['predicted_s']);

        return [
            'predictable' => true,
            'not_predictable_reason' => null,
            'race_id' => $race['id'] ?? null,
            'basis' => array_map(static fn (array $e) => $e['model'].':'.$e['from'], $basis),
            'basis_note' => $basisNote,
            'submaximal_inputs_only' => $submaximalOnly,
            'coverage' => $coverage,
            'target' => $target + ['flat_equivalent_km' => Num::round($targetFlatM / 1000, 1)],
            'form_window_days' => $formDays,
            'used_recent_form' => $recent !== [],
            'estimates' => $sorted,
            'consensus_s' => $consensus,
            'range_s' => $submaximalOnly && $thresholdModel
                ? [$thresholdModel['fast_s'], $thresholdModel['slow_s']]
                : ($times ? [min($times), max($times)] : null),
            'full_range_s' => $allTimes ? [min($allTimes), max($allTimes)] : null,
            'target_pace_s_per_km' => $consensus ? Num::round($consensus / $distanceKm, 1) : null,
            'target_gap_s_per_km' => $consensus ? Num::round($consensus / ($targetFlatM / 1000), 1) : null,
            'critical_speed' => $cs,
            'reference_efforts' => $pool,
            'pacing_plan' => $consensus ? self::pacingPlan($consensus, $distanceKm, $gainM) : null,
            'model_caveat' => self::MODEL_CAVEAT,
        ];
    }

    /**
     * Even-effort quarters with a deliberate negative split (2-3 % slow out, 2-3 % fast home).
     *
     * @return list<array{quarter: int, km_from: float, km_to: float, target_pace_s_per_km: float, segment_s: float, cumulative_s: float}>
     */
    public static function pacingPlan(float $consensusS, float $distanceKm, float $gainM = 0.0): array
    {
        $factors = $distanceKm >= 20 ? [1.03, 1.00, 1.00, 0.97] : [1.02, 1.00, 0.99, 0.99];
        $average = $consensusS / $distanceKm;
        $quarterKm = $distanceKm / 4;
        $plan = [];
        $elapsed = 0.0;
        foreach ($factors as $k => $factor) {
            $i = $k + 1;
            $pace = $average * $factor;
            $segment = $pace * $quarterKm;
            $elapsed += $segment;
            $plan[] = [
                'quarter' => $i,
                'km_from' => Num::round($quarterKm * ($i - 1), 1),
                'km_to' => Num::round($quarterKm * $i, 1),
                'target_pace_s_per_km' => Num::round($pace, 1),
                'segment_s' => Num::round($segment, 0),
                'cumulative_s' => Num::round($elapsed, 0),
            ];
        }

        return $plan;
    }

    private static function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($value, 0, 10), new DateTimeZone('UTC'));
    }
}
