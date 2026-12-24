<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * What a set, and through its sets an exercise, is measured in on the Strength page: one of
 * SetMath::METRICS, plus the three things the page's rules tell apart inside a metric. Pure.
 *
 * - `perSide`: a set done on each side in turn is a series of its own (reps per side, the stored
 *   weight the total of both hands) and is never compared with a two-sided one.
 * - `estimated` (weight_reps only): the set has 1 to Rules::EST_MAX_REPS repetitions and its
 *   weight is the whole load, so a one-rep max can be estimated from it. A set of more
 *   repetitions, and every weighed set of an added-load exercise (Rules::ADDED_LOAD), is read by
 *   its kilograms and repetitions as they are.
 * - `loaded` (distance only): the carry has a weight and is ranked and drawn in kilograms; one
 *   without is ranked in metres.
 *
 * A set's measure is the first that fits: a distance is `distance`, a time is `time`, a weight
 * with repetitions is `weight_reps`, repetitions alone are `reps`; anything else has none.
 *
 * A **series** is every working set of an exercise with the same metric, side and (for a carry)
 * load. `estimated` does not split a series: it says how the exercise's weighed series is read.
 * An exercise's own measure is the one most of its recent working sets have (`ofExercise`).
 */
final class Measure
{
    private function __construct(
        public readonly string $metric,
        public readonly bool $perSide = false,
        public readonly bool $estimated = false,
        public readonly bool $loaded = false,
    ) {}

    /**
     * @param  array<string, mixed>  $set
     */
    public static function ofSet(array $set, bool $addedLoad): ?self
    {
        $side = ! empty($set['per_side']);
        $kg = $set['weight_kg'] ?? null;
        $reps = $set['reps'] ?? null;
        if (($set['distance_m'] ?? null) !== null) {
            return new self('distance', $side, false, $kg !== null);
        }
        if (($set['seconds'] ?? null) !== null) {
            return new self('time', $side);
        }
        if ($reps === null || (int) $reps < 1) {
            return null;
        }
        if ($kg !== null) {
            return new self('weight_reps', $side, ! $addedLoad && (int) $reps <= Rules::EST_MAX_REPS);
        }

        return new self('reps', $side);
    }

    /** A measure by its parts (an exercise nobody has a working set for yet is its metric, read plainly). */
    public static function of(string $metric, bool $perSide = false, bool $estimated = false, bool $loaded = false): self
    {
        $metric = in_array($metric, SetMath::METRICS, true) ? $metric : 'weight_reps';

        return new self($metric, $perSide, $estimated && $metric === 'weight_reps', $loaded && $metric === 'distance');
    }

    /**
     * The measure of an exercise: the one most of its working sets of the last two windows
     * (2 x Rules::WINDOW_DAYS days ending today) have; on a tie, or with no such set, the
     * commonest one of the latest session that has a working set. Null without any.
     *
     * @param  list<array{local_date: string, sets: list<array<string, mixed>>}>  $sessions  oldest first
     */
    public static function ofExercise(array $sessions, bool $addedLoad, string $today): ?self
    {
        $from = Dates::shift($today, -(2 * Rules::WINDOW_DAYS - 1));
        $recent = [];
        foreach ($sessions as $session) {
            if ($session['local_date'] >= $from && $session['local_date'] <= $today) {
                $recent = [...$recent, ...$session['sets']];
            }
        }
        [$best, $tied] = self::commonest($recent, $addedLoad);
        if ($best !== null && ! $tied) {
            return $best;
        }
        for ($i = count($sessions) - 1; $i >= 0; $i--) {
            [$best] = self::commonest($sessions[$i]['sets'], $addedLoad);
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * The measure most of the working sets have, the earliest one first among equals, and whether
     * another has as many.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{0: self|null, 1: bool}
     */
    public static function commonest(array $sets, bool $addedLoad): array
    {
        $counts = [];
        $first = [];
        foreach ($sets as $set) {
            $measure = SetMath::isWorking($set) ? self::ofSet($set, $addedLoad) : null;
            if ($measure === null) {
                continue;
            }
            $key = $measure->key();
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $first[$key] ??= $measure;
        }
        if ($counts === []) {
            return [null, false];
        }
        $most = max($counts);
        $winners = array_keys($counts, $most, true);

        return [$first[$winners[0]], count($winners) > 1];
    }

    /** Identity with `estimated`: two measures an exercise chooses between. */
    public function key(): string
    {
        return $this->series().($this->estimated ? '|estimated' : '');
    }

    /** Identity of the series: metric, side and (a carry's) load. */
    public function series(): string
    {
        return $this->metric.($this->perSide ? '|side' : '').($this->loaded ? '|loaded' : '');
    }

    /**
     * Whether a working set belongs to this measure's series.
     *
     * @param  array<string, mixed>  $set
     */
    public function holds(array $set): bool
    {
        if (! SetMath::isWorking($set)) {
            return false;
        }
        // added load changes only `estimated`, which is not part of a series
        $own = self::ofSet($set, false);

        return $own !== null && $own->series() === $this->series();
    }

    /** The unit the exercise is drawn in: kg, reps, s or m. */
    public function unit(): string
    {
        return match ($this->metric) {
            'weight_reps' => 'kg',
            'time' => 's',
            'distance' => $this->loaded ? 'kg' : 'm',
            default => 'reps',
        };
    }

    /**
     * The set's value in `unit()`.
     *
     * @param  array<string, mixed>  $set
     */
    public function value(array $set): ?float
    {
        $value = match ($this->unit()) {
            'kg' => $set['weight_kg'] ?? null,
            's' => $set['seconds'] ?? null,
            'm' => $set['distance_m'] ?? null,
            default => $set['reps'] ?? null,
        };

        return $value === null ? null : (float) $value;
    }

    /**
     * What orders two sets of the series, the larger the better: most kilograms then repetitions
     * (weight_reps), most repetitions (reps), most kilograms then seconds (time), most kilograms
     * then metres (distance). An unweighed hold or carry weighs nothing.
     *
     * @param  array<string, mixed>  $set
     * @return list<float>
     */
    public function rank(array $set): array
    {
        $kg = (float) ($set['weight_kg'] ?? 0.0);

        return match ($this->metric) {
            'weight_reps' => [$kg, (float) ($set['reps'] ?? 0)],
            'time' => [$kg, (float) ($set['seconds'] ?? 0.0)],
            'distance' => [$kg, (float) ($set['distance_m'] ?? 0.0)],
            default => [(float) ($set['reps'] ?? 0)],
        };
    }

    /**
     * The top set of a session: the best working set of the series by `rank()`, the earliest one
     * among equals. Warm-ups never lead.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{index: int, set: array<string, mixed>}|null index is 0-based into $sets
     */
    public function top(array $sets): ?array
    {
        $best = null;
        foreach ($sets as $i => $set) {
            if (! $this->holds($set)) {
                continue;
            }
            $rank = $this->rank($set);
            if ($best === null || $rank > $best[1]) {
                $best = [$i, $rank];
            }
        }

        return $best === null ? null : ['index' => $best[0], 'set' => $sets[$best[0]]];
    }

    /**
     * Which sets a screen tints as "the heaviest": every working set of the series that matches
     * the top set in the unit drawn (a hold also in its weight), so 3 x 140 kg done twice is two
     * tinted sets and a lighter back-off is none.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return list<bool> one per set
     */
    public function leads(array $sets): array
    {
        $top = $this->top($sets);
        $out = [];
        foreach ($sets as $set) {
            $out[] = $top !== null && $this->holds($set) && $this->lead($set) === $this->lead($top['set']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $set
     * @return list<float|null>
     */
    private function lead(array $set): array
    {
        return $this->metric === 'time'
            ? [(float) ($set['weight_kg'] ?? 0.0), $this->value($set)]
            : [$this->value($set)];
    }
}
