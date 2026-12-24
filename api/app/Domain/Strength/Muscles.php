<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * The Strength page's muscles: when each was last trained, how hard, and which ones are pinned.
 * Pure: the hard sets per muscle per day come in (HardSets, counted only for exercises whose
 * PRIMARY muscles include it: a squat does nothing for the hamstrings), the seventeen rows go out.
 *
 * - A muscle was trained on a day when that day holds at least one such hard set. `last_date` is
 *   the latest such day, `hard_sets` the number of them on it, `days` its age today.
 * - `state`: fresh up to Rules::FRESH_DAYS days, fading up to Rules::FADING_DAYS, stale after.
 * - Never trained is not zero: `last_date`, `days`, `hard_sets` and `state` are all null.
 * - Pinned: the muscles the user chose (at most Rules::MAX_PINS). Until they have chosen, the
 *   MAX_PINS with the most hard sets in the last Rules::HISTORY_DAYS days, equal ones and the
 *   missing ones in the page's order.
 *
 * Always all seventeen, in the order and groups of Rules::MUSCLE_GROUPS.
 */
final class Muscles
{
    /**
     * @param  array<string, array<string, int>>  $hard  muscle => [local date => hard sets that day]
     * @param  list<string>|null  $pins  the user's choice; null = not chosen yet
     * @return array{muscles: list<array<string, mixed>>, pins_chosen: bool}
     */
    public static function board(array $hard, ?array $pins, string $today): array
    {
        $pinned = array_flip($pins ?? self::defaultPins($hard, $today));
        $rows = [];
        foreach (Rules::muscleGroups() as $muscle => $group) {
            $days = array_filter($hard[$muscle] ?? [], fn (int $n, string $date) => $n > 0 && $date <= $today, ARRAY_FILTER_USE_BOTH);
            $last = $days === [] ? null : max(array_keys($days));
            $age = $last === null ? null : Dates::diff($last, $today);
            $rows[] = [
                'muscle' => $muscle,
                'group' => $group,
                'pinned' => isset($pinned[$muscle]),
                'last_date' => $last,
                'days' => $age,
                'hard_sets' => $last === null ? null : $days[$last],
                'state' => self::state($age),
            ];
        }

        return ['muscles' => $rows, 'pins_chosen' => $pins !== null];
    }

    /** Fresh, fading or stale by the days since the last hard set; null when there never was one. */
    public static function state(?int $days): ?string
    {
        return match (true) {
            $days === null => null,
            $days <= Rules::FRESH_DAYS => 'fresh',
            $days <= Rules::FADING_DAYS => 'fading',
            default => 'stale',
        };
    }

    /**
     * The pins of a user who has not chosen: the MAX_PINS muscles with the most hard sets in the
     * last HISTORY_DAYS days (today is day 1), equal ones and missing ones in the page's order.
     *
     * @param  array<string, array<string, int>>  $hard
     * @return list<string>
     */
    public static function defaultPins(array $hard, string $today): array
    {
        $from = Dates::shift($today, -(Rules::HISTORY_DAYS - 1));
        $totals = [];
        $order = 0;
        foreach (array_keys(Rules::muscleGroups()) as $muscle) {
            $sum = 0;
            foreach ($hard[$muscle] ?? [] as $date => $n) {
                $sum += $date >= $from && $date <= $today ? $n : 0;
            }
            $totals[$muscle] = [-$sum, $order++];
        }
        asort($totals);

        return array_slice(array_keys($totals), 0, Rules::MAX_PINS);
    }

    /**
     * The pins as stored: the page's own order, whatever order they were chosen in.
     *
     * @param  list<string>  $muscles
     * @return list<string>
     */
    public static function ordered(array $muscles): array
    {
        return array_values(array_filter(array_keys(Rules::muscleGroups()), fn (string $m) => in_array($m, $muscles, true)));
    }
}
