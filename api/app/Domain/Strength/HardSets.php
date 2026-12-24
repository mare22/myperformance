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
 *    HARD_REPS_LEFT of them were left undone. A weighed set of an added-load exercise: always.
 * 4. An unweighed set of repetitions of an exercise that is not added-load and has a weighed set
 *    in the last HISTORY_DAYS: never (the empty bar, an air squat before the real ones).
 * 5. Unweighed repetitions of a band exercise: always (the resistance is not on file).
 * 6. Any other unweighed repetitions: hard at HARD_SHARE_PCT of the most in one set in HISTORY_DAYS.
 * 7. A hold: hard at HARD_SHARE_PCT of the longest hold at that weight or more in HISTORY_DAYS.
 * 8. A carry: hard at HARD_CARRY_KG_PCT of the heaviest carry in HISTORY_DAYS; an unweighed one
 *    at HARD_SHARE_PCT of the farthest unweighed one.
 *
 * A hold of no seconds and a carry over no metres were not done: never hard.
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
            $recent = self::best($sessions, $facts, $i, Rules::WINDOW_DAYS);
            $long = self::best($sessions, $facts, $i, Rules::HISTORY_DAYS);
            $flags = [];
            foreach ($session['sets'] as $set) {
                $flags[] = self::hard($set, $addedLoad, $band, $recent['capacity'], $long);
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
     * @param  array{capacity: float|null, reps: int|null, weighed: bool, holds: list<array{0: float, 1: float}>, carry_kg: float|null, carry_m: float|null}  $long
     */
    private static function hard(array $set, bool $addedLoad, bool $band, ?float $capacity, array $long): bool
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
                if ($kg <= 0.0 || $capacity === null) {
                    return false;
                }
                $possible = Rules::CAPACITY_REPS * ($capacity / $kg - 1);

                return $possible - (int) $set['reps'] <= Rules::HARD_REPS_LEFT + self::EPS;
            case 'reps':
                if (! $addedLoad && $long['weighed']) {
                    return false;
                }

                return $band || (int) $set['reps'] >= (int) $long['reps'] * $share - self::EPS;
            case 'time':
                if ((float) $set['seconds'] <= 0.0) {
                    return false;
                }
                $longest = 0.0;
                foreach ($long['holds'] as [$k, $seconds]) {
                    $longest = $k >= $kg - self::EPS ? max($longest, $seconds) : $longest;
                }

                return (float) $set['seconds'] >= $longest * $share - self::EPS;
            case 'distance':
                if ((float) $set['distance_m'] <= 0.0) {
                    return false;
                }

                return $measure->loaded
                    ? $kg >= (float) $long['carry_kg'] * Rules::HARD_CARRY_KG_PCT / 100 - self::EPS
                    : (float) $set['distance_m'] >= (float) $long['carry_m'] * $share - self::EPS;
            default:
                return false;
        }
    }

    /**
     * What one session's working sets offer a later one to be judged against.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{capacity: float|null, reps: int|null, weighed: bool, holds: list<array{0: float, 1: float}>, carry_kg: float|null, carry_m: float|null}
     */
    private static function facts(array $sets): array
    {
        $facts = ['capacity' => null, 'reps' => null, 'weighed' => false, 'holds' => [], 'carry_kg' => null, 'carry_m' => null];
        foreach ($sets as $set) {
            // added load decides only whether a weighed set is estimated, which nothing here reads
            $measure = SetMath::isWorking($set) ? Measure::ofSet($set, false) : null;
            $kg = (float) ($set['weight_kg'] ?? 0.0);
            switch ($measure?->metric) {
                case 'weight_reps':
                    $facts['weighed'] = true;
                    $facts['capacity'] = max($facts['capacity'] ?? 0.0, $kg * (1 + min((int) $set['reps'], Rules::CAPACITY_REPS) / Rules::CAPACITY_REPS));
                    break;
                case 'reps':
                    $facts['reps'] = max($facts['reps'] ?? 0, (int) $set['reps']);
                    break;
                case 'time':
                    $facts['holds'][] = [$kg, (float) $set['seconds']];
                    break;
                case 'distance':
                    if ($measure->loaded) {
                        $facts['carry_kg'] = max($facts['carry_kg'] ?? 0.0, $kg);
                    } else {
                        $facts['carry_m'] = max($facts['carry_m'] ?? 0.0, (float) $set['distance_m']);
                    }
                    break;
            }
        }

        return $facts;
    }

    /**
     * The facts of every session in the $days days ending on the date of session $at (that day's
     * sessions included), folded into one. The sessions are oldest first, so the walk back stops
     * at the first one before the window.
     *
     * @param  list<array{local_date: string, sets: list<array<string, mixed>>}>  $sessions
     * @param  list<array<string, mixed>>  $facts
     * @return array{capacity: float|null, reps: int|null, weighed: bool, holds: list<array{0: float, 1: float}>, carry_kg: float|null, carry_m: float|null}
     */
    private static function best(array $sessions, array $facts, int $at, int $days): array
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
        $out = ['capacity' => null, 'reps' => null, 'weighed' => false, 'holds' => [], 'carry_kg' => null, 'carry_m' => null];
        foreach ($in as $j) {
            $f = $facts[$j];
            foreach (['capacity', 'reps', 'carry_kg', 'carry_m'] as $key) {
                if ($f[$key] !== null) {
                    $out[$key] = max($out[$key] ?? $f[$key], $f[$key]);
                }
            }
            $out['weighed'] = $out['weighed'] || $f['weighed'];
            $out['holds'] = [...$out['holds'], ...$f['holds']];
        }

        return $out;
    }
}
