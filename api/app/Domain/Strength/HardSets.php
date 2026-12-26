<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * Which sets of one exercise were hard ("teška serija"): near the limit, so they count for the
 * muscle they train. Pure: one exercise's sessions in, a flag per set out. An exercise that
 * trains no muscle that way (Rules::trainsMuscles: a stretch, cardio) has no hard set at all. For
 * any other, the first rule that fits a set decides:
 *
 * 1. A warm-up: never.
 * 2. An RPE on the set: hard at Rules::HARD_RPE or more.
 * 3. A weighed set (weight and reps) of an exercise that is not added-load: the capacity is the
 *    highest kg x (1 + reps / CAPACITY_REPS) of its working weighed sets in the WINDOW_DAYS days
 *    ending on the session's date (that session included); at this set's weight that allows
 *    CAPACITY_REPS x (capacity / kg - 1) repetitions, and the set is hard when at most
 *    HARD_REPS_LEFT of them were left undone. When the set has more than HARD_PEAK_REPS
 *    repetitions, a set of up to HARD_PEAK_REPS from an earlier day counts at HARD_PEAK_PCT of
 *    its capacity: a test of the maximum says how much was lifted once, not how many repetitions
 *    an ordinary day allows. On its own day it counts in full, so that the ramp up to it stays
 *    easy. A weighed set of an added-load exercise: always.
 * 4. An unweighed set of repetitions of an exercise that is not added-load and has a weighed set
 *    in the last HISTORY_DAYS: never (the empty bar, an air squat before the real ones).
 * 5. Unweighed repetitions of a band exercise: always (the resistance is not on file).
 * 6. Any other unweighed repetitions: hard at HARD_SHARE_PCT of the typical best of HISTORY_DAYS,
 *    a session's best being the most repetitions in one of its unweighed sets.
 * 7. A hold: hard at HARD_SHARE_PCT of the typical best of HISTORY_DAYS, a session's best being
 *    its longest hold at that weight or more.
 * 8. A carry: hard at HARD_CARRY_KG_PCT of the heaviest carry in HISTORY_DAYS; an unweighed one
 *    at HARD_SHARE_PCT of the typical best of HISTORY_DAYS, a session's best being its farthest
 *    unweighed carry.
 *
 * The typical best is the median of the sessions' bests: every session of the look back that has
 * such a set gives its own best, and the middle one of them is the reference (the mean of the
 * middle two when their number is even). It is the median and not the best of them all because
 * one odd set must not decide: a day's total written as a single set, or one test of the maximum,
 * would otherwise leave every ordinary set of the following HISTORY_DAYS short of hard.
 *
 * A hold of no seconds and a carry over no metres were not done: never hard, and never a
 * session's longest or farthest.
 *
 * Every look back ends on the session's date and includes that session, so the first session of
 * an exercise is judged against itself. A per-side set is one set. The capacity is a filter: it
 * is never shown and is no estimate of a maximum.
 */
final class HardSets
{
    private const EPS = 1e-9;

    /**
     * @param  list<array{local_date: string, sets: list<array<string, mixed>>}>  $sessions  one exercise's sessions, oldest first
     * @param  bool  $trains  whether the exercise can give a hard set at all (Rules::trainsMuscles)
     * @return list<list<bool>> per session, one flag per set
     */
    public static function mark(array $sessions, bool $addedLoad, bool $band, bool $trains = true): array
    {
        if (! $trains) {
            return array_map(fn (array $session) => array_fill(0, count($session['sets']), false), $sessions);
        }
        $facts = array_map(fn (array $session) => self::facts($session['sets']), $sessions);
        $out = [];
        foreach ($sessions as $i => $session) {
            $recent = self::lookBack($sessions, $facts, $i, Rules::WINDOW_DAYS);
            $long = self::lookBack($sessions, $facts, $i, Rules::HISTORY_DAYS);
            $flags = [];
            foreach ($session['sets'] as $set) {
                $flags[] = self::hard($set, $addedLoad, $band, $recent, $long);
            }
            $out[$i] = $flags;
        }

        return $out;
    }

    /**
     * @param  list<array{local_date: string, sets: list<array<string, mixed>>}>  $sessions
     * @return list<int> hard sets per session
     */
    public static function count(array $sessions, bool $addedLoad, bool $band, bool $trains = true): array
    {
        return array_map(fn (array $flags) => count(array_filter($flags)), self::mark($sessions, $addedLoad, $band, $trains));
    }

    /**
     * @param  array<string, mixed>  $set
     * @param  array{capacity: float|null, capacity_reps: float|null, weighed: bool, carry_kg: float|null, reps: list<int>, holds: list<list<array{0: float, 1: float}>>, carry_m: list<float>}  $recent
     * @param  array{capacity: float|null, capacity_reps: float|null, weighed: bool, carry_kg: float|null, reps: list<int>, holds: list<list<array{0: float, 1: float}>>, carry_m: list<float>}  $long
     */
    private static function hard(array $set, bool $addedLoad, bool $band, array $recent, array $long): bool
    {
        if (! SetMath::isWorking($set)) {
            return false;
        }
        if (($set['rpe'] ?? null) !== null) {
            return (float) $set['rpe'] >= Rules::HARD_RPE;
        }
        $measure = Measure::ofSet($set, $addedLoad);
        $kg = (float) ($set['weight_kg'] ?? 0.0);
        $share = Rules::HARD_SHARE_PCT / 100;
        switch ($measure?->metric) {
            case 'weight_reps':
                if ($addedLoad) {
                    return true;
                }
                $capacity = $recent[(int) $set['reps'] > Rules::HARD_PEAK_REPS ? 'capacity_reps' : 'capacity'];
                if ($kg <= 0.0 || $capacity === null) {
                    return false;
                }
                $possible = Rules::CAPACITY_REPS * ($capacity / $kg - 1);

                return $possible - (int) $set['reps'] <= Rules::HARD_REPS_LEFT + self::EPS;
            case 'reps':
                if (! $addedLoad && $long['weighed']) {
                    return false;
                }

                return $band || (int) $set['reps'] >= self::typical($long['reps']) * $share - self::EPS;
            case 'time':
                if ((float) $set['seconds'] <= 0.0) {
                    return false;
                }
                // each session's longest hold at this weight or more; a session without one has no say
                $longest = [];
                foreach ($long['holds'] as $holds) {
                    $at = array_column(array_filter($holds, fn (array $hold) => $hold[0] >= $kg - self::EPS), 1);
                    if ($at !== []) {
                        $longest[] = max($at);
                    }
                }

                return (float) $set['seconds'] >= self::typical($longest) * $share - self::EPS;
            case 'distance':
                if ((float) $set['distance_m'] <= 0.0) {
                    return false;
                }

                return $measure->loaded
                    ? $kg >= (float) $long['carry_kg'] * Rules::HARD_CARRY_KG_PCT / 100 - self::EPS
                    : (float) $set['distance_m'] >= self::typical($long['carry_m']) * $share - self::EPS;
            default:
                return false;
        }
    }

    /**
     * What one session's working sets offer a later one to be judged against: its capacity (and as
     * `capacity_later` the one with its singles and doubles cut, see rule 3), its most unweighed
     * repetitions, its holds as [kg, seconds], its heaviest carry and its farthest unweighed one.
     * A hold of no seconds and an unweighed carry over no metres are left out.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{capacity: float|null, capacity_later: float|null, reps: int|null, weighed: bool, holds: list<array{0: float, 1: float}>, carry_kg: float|null, carry_m: float|null}
     */
    private static function facts(array $sets): array
    {
        $facts = ['capacity' => null, 'capacity_later' => null, 'reps' => null, 'weighed' => false, 'holds' => [], 'carry_kg' => null, 'carry_m' => null];
        foreach ($sets as $set) {
            // added load decides only whether a weighed set is estimated, which nothing here reads
            $measure = SetMath::isWorking($set) ? Measure::ofSet($set, false) : null;
            $kg = (float) ($set['weight_kg'] ?? 0.0);
            switch ($measure?->metric) {
                case 'weight_reps':
                    $facts['weighed'] = true;
                    $own = $kg * (1 + min((int) $set['reps'], Rules::CAPACITY_REPS) / Rules::CAPACITY_REPS);
                    $facts['capacity'] = max($facts['capacity'] ?? 0.0, $own);
                    $facts['capacity_later'] = max($facts['capacity_later'] ?? 0.0, (int) $set['reps'] > Rules::HARD_PEAK_REPS ? $own : $own * Rules::HARD_PEAK_PCT / 100);
                    break;
                case 'reps':
                    $facts['reps'] = max($facts['reps'] ?? 0, (int) $set['reps']);
                    break;
                case 'time':
                    if ((float) $set['seconds'] > 0.0) {
                        $facts['holds'][] = [$kg, (float) $set['seconds']];
                    }
                    break;
                case 'distance':
                    if ($measure->loaded) {
                        $facts['carry_kg'] = max($facts['carry_kg'] ?? 0.0, $kg);
                    } elseif ((float) $set['distance_m'] > 0.0) {
                        $facts['carry_m'] = max($facts['carry_m'] ?? 0.0, (float) $set['distance_m']);
                    }
                    break;
            }
        }

        return $facts;
    }

    /**
     * The facts of every session in the $days days ending on the date of session $at (that day's
     * sessions included), put together: the highest capacity (and as `capacity_reps` the one a set
     * of more than HARD_PEAK_REPS repetitions is judged against: that day's in full, an earlier
     * day's as its `capacity_later`), whether any set was weighed and the heaviest carry of them
     * all, and, for the typical bests, each session's own most repetitions, holds and farthest
     * unweighed carry. The sessions are oldest first, so the walk back stops at the first one
     * before the window.
     *
     * @param  list<array{local_date: string, sets: list<array<string, mixed>>}>  $sessions
     * @param  list<array<string, mixed>>  $facts
     * @return array{capacity: float|null, capacity_reps: float|null, weighed: bool, carry_kg: float|null, reps: list<int>, holds: list<list<array{0: float, 1: float}>>, carry_m: list<float>}
     */
    private static function lookBack(array $sessions, array $facts, int $at, int $days): array
    {
        $date = $sessions[$at]['local_date'];
        $from = Dates::shift($date, -($days - 1));
        $in = [];
        for ($j = $at; $j >= 0 && $sessions[$j]['local_date'] >= $from; $j--) {
            $in[] = $j;
        }
        for ($j = $at + 1; $j < count($sessions) && $sessions[$j]['local_date'] === $date; $j++) {
            $in[] = $j;
        }
        $out = ['capacity' => null, 'capacity_reps' => null, 'weighed' => false, 'carry_kg' => null, 'reps' => [], 'holds' => [], 'carry_m' => []];
        foreach ($in as $j) {
            $f = $facts[$j];
            $f['capacity_reps'] = $f[$sessions[$j]['local_date'] === $date ? 'capacity' : 'capacity_later'];
            foreach (['capacity', 'capacity_reps', 'carry_kg'] as $key) {
                if ($f[$key] !== null) {
                    $out[$key] = max($out[$key] ?? $f[$key], $f[$key]);
                }
            }
            $out['weighed'] = $out['weighed'] || $f['weighed'];
            foreach (['reps', 'carry_m'] as $key) {
                if ($f[$key] !== null) {
                    $out[$key][] = $f[$key];
                }
            }
            if ($f['holds'] !== []) {
                $out['holds'][] = $f['holds'];
            }
        }

        return $out;
    }

    /**
     * The typical best: the median of the sessions' bests, the mean of the middle two when their
     * number is even. A judged set's own session is always among them; with none there is nothing
     * to fall short of. Direction reads a window's typical best with it too.
     *
     * @param  list<int|float>  $bests  one per session that has one
     */
    public static function typical(array $bests): float
    {
        if ($bests === []) {
            return 0.0;
        }
        sort($bests);
        $middle = intdiv(count($bests), 2);

        return count($bests) % 2 === 1 ? (float) $bests[$middle] : ($bests[$middle - 1] + $bests[$middle]) / 2;
    }
}
