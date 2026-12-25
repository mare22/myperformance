<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * Whether an exercise is going up, holding or going down: its last window against the one before
 * it (Rules::WINDOW_DAYS days each), in its own measure. Pure: the caller hands in the working
 * sets of each window, one list per session.
 *
 * - Fewer than Rules::DIRECTION_MIN_SESSIONS sessions in either window is no answer (null), and
 *   "down" needs Rules::DIRECTION_MIN_SESSIONS_DOWN in the last one: two thin weeks are not a loss.
 *   Numbers that say down with fewer sessions than that are no answer either (null), never level.
 * - `B` is the best set of the window before: the highest estimate for an estimated measure, the
 *   top set (Measure::rank) for the others. Up is tested first, then down; the rest is level.
 *
 * | Measure | Up: a set of the last window has | Down: the best of the last window has |
 * | --- | --- | --- |
 * | weight, estimated | an estimate UP_PCT over B's, or more kg at B's reps or more | an estimate DOWN_PCT under B's, and DOWN_PCT less kg at every repetition count the sessions' top sets share |
 * | weight, not estimated | B's kg or more with REPS_UP more reps, or more kg with at most REPS_SLACK fewer | B's kg or less with REPS_SLACK fewer reps, or KG_DOWN_PCT less kg without more reps |
 * | reps | REPS_UP more | REPS_SLACK or REPS_DOWN_PCT fewer, the larger; so has the typical best |
 * | time, at B's kg or more | TIME_UP_S or TIME_UP_PCT longer, the larger | TIME_DOWN_S or TIME_DOWN_PCT shorter, the larger; so has the typical best |
 * | distance, with a weight | more kg over B's metres, or CARRY_PCT more metres at B's kg | less kg and no farther, or CARRY_PCT fewer metres at B's kg |
 * | distance, without one | CARRY_PCT more metres | CARRY_PCT fewer metres; so has the typical best |
 *
 * Repetitions, a hold and an unweighed carry need the typical best as a second witness of "down",
 * because one odd set must not decide: a day's total written as a single set, or one test of the
 * maximum, is a B no ordinary set comes near, and would turn every ordinary week of the next
 * window into a fall. The typical best is the median of a window's sessions' bests
 * (HardSets::typical), and from the window before to the last one it has to fall by the same
 * margin as the best. When it has not, the answer is level. "Up" asks for no second witness: one
 * better set is a rise.
 *
 * The estimated "down" compares only each session's top set, and only at a repetition count both
 * windows have: a block of heavy triples after a block of fives estimates lower and is not a loss,
 * and an unmarked warm-up must not fake a shared count. No shared count: never down.
 */
final class Direction
{
    public const UP = 'up';

    public const LEVEL = 'level';

    public const DOWN = 'down';

    private const EPS = 1e-9;

    /**
     * @param  list<list<array<string, mixed>>>  $before  the series' working sets per session of the window before
     * @param  list<list<array<string, mixed>>>  $now  the same for the last window
     * @param  list<array<string, mixed>>  $beforeMaxes  maxes on file dated in the window before: sets for an estimate and nothing else, never sessions
     * @param  list<array<string, mixed>>  $nowMaxes  the same for the last window
     */
    public static function of(Measure $measure, array $before, array $now, array $beforeMaxes = [], array $nowMaxes = []): ?string
    {
        $before = array_values(array_filter($before, fn (array $sets) => $sets !== []));
        $now = array_values(array_filter($now, fn (array $sets) => $sets !== []));

        return match (true) {
            $measure->metric === 'weight_reps' && $measure->estimated => self::estimated($before, $now, $beforeMaxes, $nowMaxes),
            $measure->metric === 'weight_reps' => self::weighed($measure, $before, $now),
            $measure->metric === 'reps' => self::reps($measure, $before, $now),
            $measure->metric === 'time' => self::time($measure, $before, $now),
            default => self::distance($measure, $before, $now),
        };
    }

    /**
     * Two series of one exercise (the loaded and the unloaded sets of an added-load exercise): up
     * if either is up, down only if one is down and neither is up.
     */
    public static function either(?string $a, ?string $b): ?string
    {
        foreach ([self::UP, self::DOWN, self::LEVEL] as $answer) {
            if ($a === $answer || $b === $answer) {
                return $answer;
            }
        }

        return null;
    }

    /**
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     * @param  list<array<string, mixed>>  $beforeMaxes
     * @param  list<array<string, mixed>>  $nowMaxes
     */
    private static function estimated(array $before, array $now, array $beforeMaxes, array $nowMaxes): ?string
    {
        $withEstimate = fn (array $sets) => array_filter($sets, fn (array $set) => self::estimate($set) !== null) !== [];
        $counted = [count(array_filter($before, $withEstimate)), count(array_filter($now, $withEstimate))];
        if (min($counted) < Rules::DIRECTION_MIN_SESSIONS) {
            return null;
        }
        $best = null;
        foreach ([...array_merge(...$before), ...$beforeMaxes] as $set) {
            $e = self::estimate($set);
            if ($e !== null && ($best === null || [$e, (float) $set['weight_kg']] > [$best['e'], $best['kg']])) {
                $best = ['e' => $e, 'kg' => (float) $set['weight_kg'], 'reps' => (int) $set['reps']];
            }
        }
        $nowSets = [...array_merge(...$now), ...$nowMaxes];
        $nowBest = null;
        foreach ($nowSets as $set) {
            $e = self::estimate($set);
            $nowBest = $e === null ? $nowBest : max($nowBest ?? $e, $e);
            if (($e !== null && $e >= $best['e'] * (1 + Rules::UP_PCT / 100) - self::EPS)
                || ((float) $set['weight_kg'] > $best['kg'] + self::EPS && (int) $set['reps'] >= $best['reps'])) {
                return self::UP;
            }
        }
        $down = $nowBest <= $best['e'] * (1 - Rules::DOWN_PCT / 100) + self::EPS && self::lighterAtSharedReps($before, $now);

        return $down ? self::fall($counted[1]) : self::LEVEL;
    }

    /**
     * What a fall is called: down with enough sessions in the last window to say so, and with
     * fewer no answer at all. It is not level: the numbers went down, there are only too few of
     * them yet.
     */
    private static function fall(int $sessions): ?string
    {
        return $sessions >= Rules::DIRECTION_MIN_SESSIONS_DOWN ? self::DOWN : null;
    }

    /**
     * Each session's top set only: at least one repetition count is in both windows, and at every
     * such count the best weight of the last window is DOWN_PCT under the one before.
     *
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     */
    private static function lighterAtSharedReps(array $before, array $now): bool
    {
        $measure = Measure::of('weight_reps');
        $tops = function (array $sessions) use ($measure): array {
            $byReps = [];
            foreach ($sessions as $sets) {
                // the series is the caller's: rank the sets as they are, whichever side they are on
                $top = null;
                foreach ($sets as $set) {
                    $top = $top === null || $measure->rank($set) > $measure->rank($top) ? $set : $top;
                }
                if ($top !== null) {
                    $byReps[(int) $top['reps']] = max($byReps[(int) $top['reps']] ?? 0.0, (float) $top['weight_kg']);
                }
            }

            return $byReps;
        };
        $was = $tops($before);
        $is = $tops($now);
        $shared = array_intersect_key($is, $was);
        if ($shared === []) {
            return false;
        }
        foreach ($shared as $reps => $kg) {
            if ($kg > $was[$reps] * (1 - Rules::DOWN_PCT / 100) + self::EPS) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     */
    private static function weighed(Measure $measure, array $before, array $now): ?string
    {
        if (min(count($before), count($now)) < Rules::DIRECTION_MIN_SESSIONS) {
            return null;
        }
        $nowSets = array_merge(...$now);
        [$kg, $reps] = $measure->rank(self::best($measure, array_merge(...$before)));
        foreach ($nowSets as $set) {
            [$k, $r] = $measure->rank($set);
            if (($k >= $kg - self::EPS && $r >= $reps + Rules::REPS_UP) || ($k > $kg + self::EPS && $r >= $reps - Rules::REPS_SLACK)) {
                return self::UP;
            }
        }
        [$k, $r] = $measure->rank(self::best($measure, $nowSets));
        $down = ($k <= $kg + self::EPS && $r <= $reps - Rules::REPS_SLACK)
            || ($k <= $kg * (1 - Rules::KG_DOWN_PCT / 100) + self::EPS && $r <= $reps);

        return $down ? self::fall(count($now)) : self::LEVEL;
    }

    /**
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     */
    private static function reps(Measure $measure, array $before, array $now): ?string
    {
        if (min(count($before), count($now)) < Rules::DIRECTION_MIN_SESSIONS) {
            return null;
        }
        [$was] = $measure->rank(self::best($measure, array_merge(...$before)));
        [$is] = $measure->rank(self::best($measure, array_merge(...$now)));
        if ($is >= $was + Rules::REPS_UP) {
            return self::UP;
        }
        $reps = fn (array $set): float => $measure->rank($set)[0];
        $fell = fn (float $was, float $is): bool => $is <= $was - max(Rules::REPS_SLACK, $was * Rules::REPS_DOWN_PCT / 100) + self::EPS;
        $down = $fell($was, $is) && $fell(self::typical($before, $reps), self::typical($now, $reps));

        return $down ? self::fall(count($now)) : self::LEVEL;
    }

    /**
     * A hold is compared at the weight of the best one before or more; a last window with only
     * lighter holds is neither up nor down.
     *
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     */
    private static function time(Measure $measure, array $before, array $now): ?string
    {
        if (min(count($before), count($now)) < Rules::DIRECTION_MIN_SESSIONS) {
            return null;
        }
        [$kg, $seconds] = $measure->rank(self::best($measure, array_merge(...$before)));
        $longest = null;
        foreach (array_merge(...$now) as $set) {
            [$k, $s] = $measure->rank($set);
            if ($k >= $kg - self::EPS) {
                $longest = max($longest ?? $s, $s);
            }
        }
        if ($longest === null) {
            return self::LEVEL;
        }
        if ($longest >= $seconds + max(Rules::TIME_UP_S, $seconds * Rules::TIME_UP_PCT / 100) - self::EPS) {
            return self::UP;
        }
        // a hold with less weight than the best one before has no say in a session's longest
        $held = fn (array $set): float => $measure->rank($set)[0] >= $kg - self::EPS ? $measure->rank($set)[1] : 0.0;
        $fell = fn (float $was, float $is): bool => $is <= $was - max(Rules::TIME_DOWN_S, $was * Rules::TIME_DOWN_PCT / 100) + self::EPS;
        $down = $fell($seconds, $longest) && $fell(self::typical($before, $held), self::typical($now, $held));

        return $down ? self::fall(count($now)) : self::LEVEL;
    }

    /**
     * @param  list<list<array<string, mixed>>>  $before
     * @param  list<list<array<string, mixed>>>  $now
     */
    private static function distance(Measure $measure, array $before, array $now): ?string
    {
        if (min(count($before), count($now)) < Rules::DIRECTION_MIN_SESSIONS) {
            return null;
        }
        $nowSets = array_merge(...$now);
        [$kg, $metres] = $measure->rank(self::best($measure, array_merge(...$before)));
        foreach ($nowSets as $set) {
            [$k, $m] = $measure->rank($set);
            if (($k > $kg + self::EPS && $m >= $metres - self::EPS)
                || ($k >= $kg - self::EPS && $m >= $metres * (1 + Rules::CARRY_PCT / 100) - self::EPS)) {
                return self::UP;
            }
        }
        [$k, $m] = $measure->rank(self::best($measure, $nowSets));
        $fell = fn (float $was, float $is): bool => $is <= $was * (1 - Rules::CARRY_PCT / 100) + self::EPS;
        if ($measure->loaded) {
            $down = ($k < $kg - self::EPS && $m <= $metres + self::EPS) || (abs($k - $kg) <= self::EPS && $fell($metres, $m));
        } else {
            $far = fn (array $set): float => $measure->rank($set)[1];
            $down = $fell($metres, $m) && $fell(self::typical($before, $far), self::typical($now, $far));
        }

        return $down ? self::fall(count($now)) : self::LEVEL;
    }

    /**
     * The best of the sets by the measure's rank (the earliest among equals).
     *
     * @param  non-empty-list<array<string, mixed>>  $sets
     * @return array<string, mixed>
     */
    private static function best(Measure $measure, array $sets): array
    {
        $best = $sets[0];
        foreach ($sets as $set) {
            $best = $measure->rank($set) > $measure->rank($best) ? $set : $best;
        }

        return $best;
    }

    /**
     * The typical best of a window: the median of its sessions' bests, a session's best being the
     * most any of its sets has. A session where that is nothing (no hold at the weight compared, a
     * carry over no metres) has no say.
     *
     * @param  list<non-empty-list<array<string, mixed>>>  $sessions
     * @param  callable(array<string, mixed>): float  $value
     */
    private static function typical(array $sessions, callable $value): float
    {
        $bests = array_map(fn (array $sets): float => max(array_map($value, $sets)), $sessions);

        return HardSets::typical(array_values(array_filter($bests, fn (float $best) => $best > 0.0)));
    }

    /** @param  array<string, mixed>  $set */
    private static function estimate(array $set): ?float
    {
        return ($set['weight_kg'] ?? null) === null || ($set['reps'] ?? null) === null
            ? null : SetMath::estimate((float) $set['weight_kg'], (int) $set['reps']);
    }
}
