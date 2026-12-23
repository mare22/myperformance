<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Models\DailyLoad;

/**
 * A month of training as a calendar grid (the feed's month view): one cell per day from the
 * week start before the 1st to the week end after the last day, so the grid follows the user's
 * week start. Every filter of the contract applies except the window, which the month sets.
 *
 * A cell is one of four facts, never confused:
 *   active        sessions on file; sums of what was measured (load a floor when some session
 *                 has none: `load_partial`)
 *   rest          no session, a real zero
 *   future        not lived yet: every figure null
 *   before_data   before the first activity on file: every figure null
 *
 * Heat is the day's load against this user's own last year: HEAT_LEVELS steps whose edges are
 * the quartiles of their non-zero daily loads (`heat.edges`, shipped so no client restates them).
 */
final class CalendarPayload
{
    public const HEAT_DAYS = 365;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $unreadable = [];
        $month = is_string($query['month'] ?? null) ? trim($query['month']) : null;
        if ($month === null || $month === '') {
            $month = Dates::monthKey($ctx->today);
        } elseif (! preg_match('/^\d{4}-\d{2}$/', $month) || ! Dates::valid($month.'-01')) {
            $unreadable[] = 'month';
            $month = Dates::monthKey($ctx->today);
        }
        $first = $month.'-01';
        $last = Dates::lastOfMonth($first);
        $gridStart = $ctx->weekStartOf($first);
        $gridEnd = Dates::shift($ctx->weekStartOf($last), 6);

        $filters = Filters::read($query, $ctx, defaultSport: 'all', defaultRange: 'all')->between($gridStart, $gridEnd);
        $ignored = array_values(array_intersect(['range', 'start', 'end'], array_keys($query)));
        $filters->unreadable = array_values(array_diff(array_merge($filters->unreadable, $unreadable), ['range', 'start', 'end']));

        $byDay = Volume::byDay(SessionQuery::rows($filters));
        $firstData = $ctx->firstActivityDate();
        $edges = self::heatEdges($ctx);

        $days = [];
        $month_ = ['sessions' => 0, 'active_days' => 0, 'rest_days' => 0, 'distance_m' => null, 'moving_time_s' => 0, 'load' => null,
            'load_partial' => false];
        foreach (Dates::range($gridStart, $gridEnd) as $day) {
            $rows = $byDay[$day] ?? [];
            $inMonth = $day >= $first && $day <= $last;
            if ($day > $ctx->today) {
                $state = 'future';
            } elseif ($firstData === null || $day < $firstData) {
                $state = 'before_data';
            } else {
                $state = $rows === [] ? 'rest' : 'active';
            }
            $cell = ['date' => $day, 'in_month' => $inMonth, 'is_today' => $day === $ctx->today, 'state' => $state];
            if ($state === 'future' || $state === 'before_data') {
                $cell += ['sessions' => null, 'distance_m' => null, 'moving_time_s' => null, 'load' => null,
                    'load_partial' => false, 'sports' => [], 'activities' => [], 'heat' => null];
            } else {
                $distance = Volume::sum($rows, 'distance_m');
                $load = Volume::sum($rows, 'load');
                $sports = [];
                foreach ($rows as $r) {
                    $sports[$r['sport_type']] = ($sports[$r['sport_type']] ?? 0) + 1;
                }
                arsort($sports);
                $cell += [
                    'sessions' => count($rows),
                    'distance_m' => $distance['value'],
                    'moving_time_s' => (int) array_sum(array_map(static fn ($r) => (int) ($r['moving_time_s'] ?? 0), $rows)),
                    'load' => $load['value'],
                    'load_partial' => $load['missing'] > 0 && $load['value'] !== null,
                    'sports' => array_keys($sports),
                    'activities' => array_map(static fn ($r) => [
                        'id' => (int) $r['id'], 'sport_type' => $r['sport_type'], 'name' => $r['name'],
                        'distance_m' => $r['distance_m'], 'moving_time_s' => $r['moving_time_s'], 'load' => $r['load'],
                    ], $rows),
                    'heat' => self::heat($rows === [] ? 0.0 : $load['value'], $edges),
                ];
                if ($inMonth) {
                    $month_['sessions'] += count($rows);
                    $month_[$rows === [] ? 'rest_days' : 'active_days']++;
                    $month_['moving_time_s'] += $cell['moving_time_s'];
                    if ($distance['value'] !== null) {
                        $month_['distance_m'] = round(($month_['distance_m'] ?? 0) + $distance['value'], 1);
                    } elseif ($rows === []) {
                        $month_['distance_m'] ??= 0.0;
                    }
                    if ($load['value'] !== null) {
                        $month_['load'] = round(($month_['load'] ?? 0) + $load['value'], 1);
                    } elseif ($rows === []) {
                        $month_['load'] ??= 0.0;
                    }
                    $month_['load_partial'] = $month_['load_partial'] || $load['missing'] > 0;
                }
            }
            $days[] = $cell;
        }

        $past = $first <= $ctx->today && ($firstData !== null && $last >= $firstData);

        return [
            'month' => $month,
            'start' => $first,
            'end' => $last,
            'grid_start' => $gridStart,
            'grid_end' => $gridEnd,
            'week_start' => $ctx->weekStart,
            'today' => $ctx->today,
            'prev_month' => Dates::monthKey(Dates::shift($first, -1)),
            'next_month' => Dates::monthKey(Dates::shift($last, 1)),
            'filters' => $filters->block($ctx, ['ignored' => $ignored]),
            'totals' => $past ? $month_ : null,
            'totals_unavailable' => $past ? null : ($first > $ctx->today ? 'future' : 'before_first_activity'),
            'heat' => [
                'metric' => 'load',
                'levels' => count($edges) + 1,
                'edges' => $edges,
                'basis' => 'the day\'s summed load against the quartiles of this user\'s non-zero daily loads over the last '
                    .self::HEAT_DAYS.' days; level 0 is a rest day, null an active day whose load is unknown',
            ],
            'days' => $days,
        ];
    }

    /**
     * The quartiles of the non-zero daily loads over the last year ([] without history).
     *
     * @return list<float>
     */
    public static function heatEdges(Context $ctx): array
    {
        $loads = DailyLoad::query()
            ->where('local_date', '>=', Dates::shift($ctx->today, -(self::HEAT_DAYS - 1)))
            ->where('local_date', '<=', $ctx->today)
            ->where('load', '>', 0)
            ->orderBy('load')->pluck('load')->map(fn ($v) => (float) $v)->all();
        if (count($loads) < 4) {
            return [];
        }

        return [self::quantile($loads, 0.25), self::quantile($loads, 0.5), self::quantile($loads, 0.75)];
    }

    /** @param list<float> $edges */
    public static function heat(?float $load, array $edges): ?int
    {
        if ($load === null) {
            return null;
        }
        if ($load <= 0) {
            return 0;
        }
        if ($edges === []) {
            return 1;
        }
        $level = 1;
        foreach ($edges as $edge) {
            if ($load > $edge) {
                $level++;
            }
        }

        return $level;
    }

    /** @param list<float> $sorted ascending */
    public static function quantile(array $sorted, float $q): float
    {
        $pos = (count($sorted) - 1) * $q;
        $lo = (int) floor($pos);
        $hi = min($lo + 1, count($sorted) - 1);

        return round($sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($pos - $lo), 1);
    }
}
