<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * Pure arithmetic over sets (no database, no clock): a session's totals, the top set,
 * the records per set and the percentages of a max. A set is an array with reps,
 * weight_kg, seconds, distance_m (each nullable), per_side (bool) and kind.
 *
 * - **An estimated one-rep max exists for one purpose.** `estimate()` is the marked ("≈") progress
 *   line of the Strength page's exercise screen and the direction read from it (Progress). It is
 *   never stored, never a record, never a card's one-rep max and never the base of a percentage:
 *   the heaviest set and a tested single stay typed facts, and a one-rep max is a single on file.
 * - **A missing weight is not a zero.** An unweighed set of a weight-and-reps movement adds nothing
 *   to the tonnage and makes it partial; a reps, time or distance movement has no weight to miss,
 *   so it adds nothing and does not make it partial. A session with no weight-and-reps movement
 *   has no tonnage at all (null, not 0). Tonnage is never a headline.
 * - **A per-side set is one set** ("2 x" before a one-leg movement: left then right): its reps
 *   are per side, so it counts 2 x reps repetitions and 2 x reps x weight in the tonnage (the
 *   weight is the total of both hands); it is one set wherever sets are counted.
 * - Warm-ups never count as working sets, never lead a session and never feed a card.
 */
final class SetMath
{
    public const METRICS = ['weight_reps', 'reps', 'time', 'distance'];

    /** @param  array<string, mixed>  $set */
    public static function isWorking(array $set): bool
    {
        return ($set['kind'] ?? 'normal') !== 'warmup';
    }

    /** @param  array<string, mixed>  $set */
    public static function sides(array $set): int
    {
        return ! empty($set['per_side']) ? 2 : 1;
    }

    /**
     * What a movement measures when nothing says so: a weight anywhere = weight and reps, else a
     * time, else a distance, else repetitions.
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function inferMetric(array $sets): string
    {
        foreach (['weight_kg' => 'weight_reps', 'seconds' => 'time', 'distance_m' => 'distance'] as $field => $metric) {
            foreach ($sets as $set) {
                if (($set[$field] ?? null) !== null) {
                    return $metric;
                }
            }
        }

        return 'reps';
    }

    /**
     * The set that carries a movement: heaviest weight (then more reps) for weight_reps, most reps,
     * longest hold, longest distance. Warm-ups only when there is no working set.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{index: int, set: array<string, mixed>}|null index is 0-based into $sets
     */
    public static function topSet(array $sets, string $metric): ?array
    {
        if ($sets === []) {
            return null;
        }
        $working = array_filter($sets, [self::class, 'isWorking']);
        $pool = $working !== [] ? $working : $sets;
        $field = match ($metric) {
            'weight_reps' => 'weight_kg',
            'time' => 'seconds',
            'distance' => 'distance_m',
            default => 'reps',
        };
        $best = null;
        foreach ($pool as $i => $set) {
            $value = $set[$field] ?? null;
            if ($value === null) {
                continue;
            }
            $reps = (int) ($set['reps'] ?? 0);
            if ($best === null || $value > $best[1] || ($metric === 'weight_reps' && $value == $best[1] && $reps > $best[2])) {
                $best = [$i, $value, $reps];
            }
        }

        return $best === null ? null : ['index' => $best[0], 'set' => $sets[$best[0]]];
    }

    /**
     * What one or more movements came to. `tonnage_kg` is a floor when `tonnage_partial`.
     *
     * @param  list<array{metric: string, sets: list<array<string, mixed>>}>  $exercises
     * @return array{sets: int, working_sets: int, reps: int|null, tonnage_kg: float|null, tonnage_partial: bool, seconds: float|null, distance_m: float|null}
     */
    public static function totals(array $exercises): array
    {
        $sets = $working = $reps = 0;
        $seconds = $distance = $tonnage = 0.0;
        $partial = $weighable = $counted = false;
        foreach ($exercises as $exercise) {
            $metric = $exercise['metric'];
            $weighable = $weighable || ($metric === 'weight_reps' && $exercise['sets'] !== []);
            foreach ($exercise['sets'] as $set) {
                $sets++;
                $working += self::isWorking($set) ? 1 : 0;
                $sides = self::sides($set);
                if (($set['reps'] ?? null) !== null) {
                    $reps += (int) $set['reps'] * $sides;
                    $counted = true;
                }
                $seconds += (float) ($set['seconds'] ?? 0) * $sides;
                $distance += (float) ($set['distance_m'] ?? 0) * $sides;
                if ($metric !== 'weight_reps') {
                    continue;
                }
                if (($set['weight_kg'] ?? null) === null) {
                    $partial = true;
                } elseif (($set['reps'] ?? null) !== null) {
                    $tonnage += (float) $set['weight_kg'] * (int) $set['reps'] * $sides;
                }
            }
        }

        return [
            'sets' => $sets,
            'working_sets' => $working,
            'reps' => $counted ? $reps : null,
            'tonnage_kg' => $weighable ? round($tonnage, 1) : null,
            'tonnage_partial' => $weighable && $partial,
            'seconds' => $seconds > 0 ? round($seconds, 1) : null,
            'distance_m' => $distance > 0 ? round($distance, 1) : null,
        ];
    }

    /**
     * Consecutive identical sets as one group ("3 x 5 x 80 kg"); a warm-up never folds into a
     * working set (the kind is part of the identity), and the group holding the top set says so.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return list<array<string, mixed>>
     */
    public static function groups(array $sets, ?int $topIndex = null): array
    {
        $groups = [];
        $last = null;
        foreach ($sets as $i => $set) {
            $key = json_encode([$set['reps'] ?? null, $set['weight_kg'] ?? null, $set['seconds'] ?? null,
                $set['distance_m'] ?? null, $set['kind'] ?? 'normal', ! empty($set['per_side']), $set['metric'] ?? null]);
            if ($last !== null && $last === $key) {
                $groups[count($groups) - 1]['count']++;
                $groups[count($groups) - 1]['top'] = $groups[count($groups) - 1]['top'] || $i === $topIndex;

                continue;
            }
            $groups[] = [
                'count' => 1,
                'reps' => $set['reps'] ?? null,
                'weight_kg' => $set['weight_kg'] ?? null,
                'seconds' => $set['seconds'] ?? null,
                'distance_m' => $set['distance_m'] ?? null,
                'per_side' => ! empty($set['per_side']),
                'kind' => $set['kind'] ?? 'normal',
                'top' => $i === $topIndex,
            ];
            $last = $key;
        }

        return $groups;
    }

    /**
     * The chart's unit for one movement's history: kilograms when at least half of the working sets
     * carry a weight, otherwise repetitions, then seconds, then metres; null without working sets.
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function plotUnit(array $sets): ?string
    {
        $working = array_values(array_filter($sets, [self::class, 'isWorking']));
        if ($working === []) {
            return null;
        }
        $weighed = count(array_filter($working, fn ($s) => ($s['weight_kg'] ?? null) !== null));
        if ($weighed > 0 && $weighed >= count($working) / 2) {
            return 'kg';
        }
        foreach (['reps' => 'reps', 's' => 'seconds', 'm' => 'distance_m'] as $unit => $field) {
            foreach ($working as $set) {
                if (($set[$field] ?? null) !== null) {
                    return $unit;
                }
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $set */
    public static function plotValue(array $set, ?string $unit): ?float
    {
        if ($unit === null || ! self::isWorking($set)) {
            return null;
        }
        $value = $set[['kg' => 'weight_kg', 'reps' => 'reps', 's' => 'seconds', 'm' => 'distance_m'][$unit]] ?? null;

        return $value === null ? null : (float) $value;
    }

    /**
     * The estimated one-rep max of a weighed set, kg x 36 / (37 - reps): a single is its own
     * weight. Null past Rules::EST_MAX_REPS repetitions (and without a repetition), where the
     * formula is not trusted. Unrounded: compare these as they are, round only to show.
     */
    public static function estimate(float $kg, int $reps): ?float
    {
        if ($reps < 1 || $reps > Rules::EST_MAX_REPS) {
            return null;
        }

        return $kg * 36.0 / (37.0 - $reps);
    }

    /** The nearest multiple of $step, halves up (never banker's rounding). */
    public static function roundTo(float $kg, float $step = Rules::ROUND_STEP_KG): float
    {
        return round(floor($kg / $step + 0.5) * $step, 2);
    }

    /**
     * The plates on each side of the bar for a total, heaviest first; [] is the empty bar, null a
     * weight under the bar or one the plate set cannot make exactly.
     *
     * @return list<float>|null
     */
    public static function platesPerSide(float $total, float $bar = Rules::BAR_KG): ?array
    {
        $side = ($total - $bar) / 2.0;
        if ($side < -1e-9) {
            return null;
        }
        $out = [];
        foreach (Rules::PLATES_KG as $plate) {
            while ($side >= $plate - 1e-9) {
                $out[] = $plate;
                $side -= $plate;
            }
        }

        return $side <= 1e-6 ? $out : null;
    }

    /**
     * The percentage table of a one-rep max (40-100 %, rounded to 2,5 kg), with the exact figure
     * and, on a barbell lift, the plates per side.
     *
     * @return list<array{pct: int, kg: float, exact_kg: float, heavy: bool, plates: list<float>|null}>
     */
    public static function percentages(float $oneRm, bool $barbell): array
    {
        $rows = [];
        foreach (Rules::percentSteps() as $pct) {
            $exact = $oneRm * $pct / 100.0;
            $kg = self::roundTo($exact);
            $rows[] = [
                'pct' => $pct,
                'kg' => $kg,
                'exact_kg' => round($exact, 2),
                'heavy' => $pct >= Rules::HEAVY_PCT,
                'plates' => $barbell ? self::platesPerSide($kg) : null,
            ];
        }

        return $rows;
    }

    /**
     * The heaviest weight at every rep count, heaviest first: the honest answer to "was 60 x 8
     * better than 70 x 3" (two measurements, no model). A tie on weight keeps the earlier date
     * (when the record was set), and a test over a logged set on the same day.
     *
     * @param  list<array{reps: int, weight_kg: float, local_date: string, session_id: int|null, tested: bool}>  $candidates
     * @return list<array{reps: int, weight_kg: float, local_date: string, session_id: int|null, tested: bool}>
     */
    public static function records(array $candidates): array
    {
        $best = [];
        foreach ($candidates as $row) {
            if ($row['reps'] < 1) {
                continue;
            }
            $current = $best[$row['reps']] ?? null;
            if ($current === null || $row['weight_kg'] > $current['weight_kg']
                || ($row['weight_kg'] == $current['weight_kg'] && ($row['local_date'] < $current['local_date']
                    || ($row['local_date'] === $current['local_date'] && $row['tested'] && ! $current['tested'])))) {
                $best[$row['reps']] = $row;
            }
        }
        $out = array_values($best);
        usort($out, fn ($a, $b) => [$b['weight_kg'], $b['reps']] <=> [$a['weight_kg'], $a['reps']]);

        return $out;
    }
}
