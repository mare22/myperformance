<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Payloads\Dates;
use App\Models\DailyLoad;

/**
 * Fitness, fatigue and form carried forward over the load the plan still intends to spend.
 * Tier C, and labelled as such wherever it is drawn: measured
 * CTL/ATL on the anchor day carried over the plan's own load estimates, plus the assumption that
 * the remaining sessions happen as written. A description, never a verdict.
 *
 * Anchored on the last curve row before today (today's row already exists at 09:00 with the
 * morning's silence in it). It stops at the first day whose cost the plan declined to give: a
 * dash is not a zero, and a projection that ran through it would invent a recovery day. A day
 * already started takes whichever is larger of the plan and what is recorded so far.
 */
final class PlanProjection
{
    public const TIER = 'C';

    /**
     * @param  list<array<string, mixed>>  $sessions  PlanMatcher rows (date, date_end, is_rest, load_planned)
     * @return array<string, mixed>
     */
    public static function build(array $sessions, string $today, string $through): array
    {
        $anchor = DailyLoad::query()->where('local_date', '<', $today)->whereNotNull('ctl')
            ->orderByDesc('local_date')->first(['local_date', 'ctl', 'atl']);
        if ($anchor === null) {
            return [
                'tier' => self::TIER, 'available' => false, 'reason' => 'no_load_curve',
                'days' => [], 'anchor_date' => null, 'anchor_ctl' => null, 'anchor_atl' => null,
                'through' => $through, 'stops_at' => null, 'stops_reason' => null, 'basis' => self::basis(null),
            ];
        }
        $actual = DailyLoad::query()->where('local_date', '>=', $today)->pluck('load', 'local_date')
            ->mapWithKeys(fn ($load, $date) => [substr((string) $date, 0, 10) => $load === null ? null : (float) $load])->all();

        $cost = [];
        foreach ($sessions as $s) {
            foreach (PlanMatcher::days($s) as $day) {
                if ($s['is_rest']) {
                    $cost[$day] ??= 0.0;

                    continue;
                }
                if ($s['load_planned'] === null) {
                    $cost[$day] = null;
                } elseif (! array_key_exists($day, $cost) || $cost[$day] !== null) {
                    // a multi-day session's load is spent on its first day
                    $cost[$day] = ($cost[$day] ?? 0.0) + ($day === $s['date'] ? (float) $s['load_planned'] : 0.0);
                }
            }
        }

        $anchorDate = $anchor->local_date->format('Y-m-d');
        $ctl = (float) $anchor->ctl;
        $atl = (float) $anchor->atl;
        $cursor = $anchorDate;
        $days = [];
        $stopsAt = null;
        while ($cursor < $through) {
            $cursor = Dates::shift($cursor, 1);
            $planned = array_key_exists($cursor, $cost) ? $cost[$cursor] : 0.0;
            if ($planned === null) {
                $stopsAt = $cursor;
                break;
            }
            if ($cursor <= $today) {
                $planned = max($planned, (float) ($actual[$cursor] ?? 0.0));
            }
            // the morning's form is yesterday's fitness minus yesterday's fatigue (as daily_loads stores it)
            $days[] = [
                'date' => $cursor,
                'planned_load' => round($planned, 1),
                'tsb_morning' => round($ctl - $atl, 1),
                'ctl' => round($ctl, 1),
                'atl' => round($atl, 1),
            ];
            $ctl += ($planned - $ctl) / Load::CTL_DAYS;
            $atl += ($planned - $atl) / Load::ATL_DAYS;
        }

        return [
            'tier' => self::TIER,
            'available' => true,
            'reason' => null,
            'days' => $days,
            'anchor_date' => $anchorDate,
            'anchor_ctl' => round((float) $anchor->ctl, 1),
            'anchor_atl' => round((float) $anchor->atl, 1),
            'through' => $through,
            'stops_at' => $stopsAt,
            // a code for the screen; the English sentence is in basis
            'stops_reason' => $stopsAt === null ? null : 'load_not_given',
            'basis' => self::basis($stopsAt),
        ];
    }

    private static function basis(?string $stopsAt): string
    {
        return 'Projection, not measurement (Tier C): measured CTL/ATL on the anchor date carried forward over the plan\'s '
            .'own load estimates, assuming the remaining sessions happen as written. Days already started take whichever is '
            .'larger of the plan and what is recorded so far.'
            .($stopsAt === null ? '' : " It stops at {$stopsAt}: the plan gives no load for that day, and a dash is not a zero.");
    }
}
