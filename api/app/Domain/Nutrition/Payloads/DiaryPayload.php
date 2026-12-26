<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\DayLog;
use App\Domain\Nutrition\Goals;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;

/**
 * The diary: one day as MyFitnessPal lays it out - Goal - Food + Exercise = Remaining, the three
 * macros against their goals, then the day in its meal slots with each slot's sums (the one
 * server-side slot_totals), plus a compact strip of the day's week.
 *
 * Missing is not zero: a day with nothing logged has `food_kcal` and `remaining_kcal` null; a
 * meal still waiting to be processed makes its slot and the day a floor (`floor: true`, "≥"); a
 * macro some item does not state makes that macro's eaten total null. Being over the goal is
 * `over: true` (the screen hatches the same hue, never red).
 */
final class DiaryPayload
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx, string $date): array
    {
        $weekStart = $ctx->weekStartOf($date);
        $weekEnd = Dates::shift($weekStart, 6);
        $log = DayLog::load(min($weekStart, $date), max($weekEnd, $date));
        $week = Dates::range($weekStart, $weekEnd);

        $totals = [];
        $unparsed = [];
        $days = [];
        foreach ($week as $d) {
            $days[$d] = $log->day($d);
            $totals[$d] = $days[$d]['logged'] ? $days[$d]['totals'] : [];
            $unparsed[$d] = $days[$d]['unparsed'];
        }
        $goals = new Goals($ctx);
        $targets = $goals->targets($week, $totals, $unparsed);
        $target = $targets[$date];
        $day = $days[$date];

        return [
            'date' => $date,
            'today' => $ctx->today,
            'is_today' => $date === $ctx->today,
            'is_future' => $date > $ctx->today,
            'timezone' => $ctx->timezone,
            'week_start' => $ctx->weekStart,
            'prev_date' => Dates::shift($date, -1),
            'next_date' => Dates::shift($date, 1),
            'logged' => $day['logged'],
            'energy' => self::energy($target, $day),
            'macros' => self::macros($target, $day),
            'goal' => self::goal($target),
            'totals' => $day['logged'] ? $day['totals'] : null,
            'unparsed' => $day['unparsed'],
            'pending_ids' => $day['pending_ids'],
            'needs_input_ids' => $day['needs_input_ids'],
            'slots' => $log->slots($date),
            'week' => [
                'start' => $weekStart,
                'end' => $weekEnd,
                'days' => array_map(fn (string $d) => self::stripDay($ctx, $d, $days[$d], $targets[$d]), $week),
            ],
            'freshness' => $goals->freshness($date, $date),
            'caveats' => self::caveats($target, $day),
        ];
    }

    /**
     * The MyFitnessPal equation. goal = the day before training (base + adjustment), exercise =
     * the training the goal credits, food = what was eaten (costed meals), remaining = goal - food +
     * exercise. Ranges ride beside the goal; `remaining_floor` says remaining is an upper bound
     * (a meal is still waiting); `over` that food passed the goal.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    public static function energy(array $target, array $day): array
    {
        $base = $target['base'];
        $adjust = (int) $target['adjustment_kcal'];
        $goal = $base['kcal'] === null ? null : (int) $base['kcal'] + $adjust;
        $exercise = $target['not_computable'] === null ? (float) ($target['training']['kcal'] ?? 0.0) : null;
        $food = $day['logged'] ? $day['totals']['kcal'] : null;
        $total = $target['kcal'];

        return [
            'goal_kcal' => $goal,
            'goal_low' => $base['low'] === null ? null : (int) $base['low'] + $adjust,
            'goal_high' => $base['high'] === null ? null : (int) $base['high'] + $adjust,
            'goal_source' => $base['source'],
            'exercise_kcal' => $exercise,
            'exercise_gross_kcal' => $target['not_computable'] === null ? ($target['training']['gross_kcal'] ?? null) : null,
            'food_kcal' => $food,
            'food_floor' => (bool) $day['floor'],
            'total_goal_kcal' => $total,
            'remaining_kcal' => $total === null || $food === null ? null : Num::round($total - $food, 1),
            'remaining_floor' => (bool) $day['floor'],
            'over' => $total !== null && $food !== null && $food > $total,
            'not_computable' => $target['not_computable'],
        ];
    }

    /**
     * Protein, carbs and fat: eaten against the goal row's macro goal (none without one).
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    public static function macros(array $target, array $day): array
    {
        $m = $target['macros'];
        $out = ['mode' => $m['mode'] ?? null, 'reason' => $m['reason'] ?? null, 'percent_goal' => $m['percent'] ?? null];
        foreach (['protein_g', 'carb_g', 'fat_g'] as $key) {
            $eaten = $day['logged'] ? $day['totals'][$key] : null;
            $goal = $m[$key] ?? null;
            $out[$key] = [
                'eaten' => $eaten,
                'goal' => $goal,
                'remaining' => $eaten === null || $goal === null ? null : Num::round($goal - $eaten, 1),
                'floor' => (bool) $day['floor'],
                'over' => $eaten !== null && $goal !== null && $eaten > $goal,
            ];
        }
        if (isset($m['clamped_kcal'])) {
            $out['clamped_kcal'] = $m['clamped_kcal'];
        }
        if (isset($m['per_kg'])) {
            $out['per_kg'] = $m['per_kg'];
        }

        return $out;
    }

    /**
     * The goal's makings for the "i": base (whose number, range, estimate beside it, BMR inputs),
     * training (gross, netted, mode, missing energy), the adjustment, the goal row and the caveats.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    public static function goal(array $target): array
    {
        return [
            'kcal' => $target['kcal'],
            'not_computable' => $target['not_computable'],
            'source' => $target['source'],
            'is_future' => $target['is_future'],
            'base' => $target['base'],
            'training' => $target['training'],
            'adjustment_kcal' => $target['adjustment_kcal'],
            'goal_row' => $target['goal_row'],
            'basis' => $target['basis'],
            'caveats' => array_values(array_unique($target['caveats'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $day
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private static function stripDay(Context $ctx, string $d, array $day, array $target): array
    {
        return [
            'date' => $d,
            'is_today' => $d === $ctx->today,
            'is_future' => $d > $ctx->today,
            'logged' => $day['logged'],
            'kcal' => $day['logged'] ? $day['totals']['kcal'] : null,
            'floor' => $day['floor'],
            'unparsed' => $day['unparsed'],
            'goal_kcal' => $d > $ctx->today ? null : $target['kcal'],
            'over' => $day['logged'] && $d <= $ctx->today && $target['kcal'] !== null
                && $day['totals']['kcal'] !== null && $day['totals']['kcal'] > $target['kcal'],
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $day
     * @return list<string>
     */
    private static function caveats(array $target, array $day): array
    {
        $out = $target['caveats'];
        if (! $day['logged']) {
            $out[] = 'nothing_logged';
        }
        if ($day['logged'] && $day['totals']['kcal'] !== null) {
            foreach (['protein_g', 'carb_g', 'fat_g'] as $m) {
                if ($day['totals'][$m] === null) {
                    $out[] = 'macro_not_stated';
                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
