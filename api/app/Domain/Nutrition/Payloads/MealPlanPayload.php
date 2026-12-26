<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\DayLog;
use App\Domain\Nutrition\Goals;
use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\PlanCosting;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Totals;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\MealPlanNote;
use App\Models\MealPlanWish;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * The Meal plan screen: one week of the meal plan against the food log.
 * Any week is reachable; a week without a plan is the plain food log in four
 * slots (`has_plan: false`, every day still with its goal and what was eaten), never an error.
 *
 * The unit of a plan is a cooking: every portion is allocated to a day by an entry, and a portion
 * eaten past the fridge days must be frozen (warnings say so). What was eaten is whatever the user
 * logged in the diary into that slot - no confirm button: `slots[].eaten` sums the slot's meals,
 * `planned` its entries, `delta` exists only when both are whole numbers.
 *
 * Status per entry is `eaten | swapped | skipped | open | unlogged`, and the week ships counts
 * only - never a percentage, and `unlogged` never reads as "missed". A future day has no goal
 * (`goal_kcal: null`; `base_kcal` is the day without training).
 */
final class MealPlanPayload
{
    public const STATUSES = ['eaten', 'swapped', 'skipped', 'open', 'unlogged'];

    /** @return array<string, mixed> */
    public static function build(Context $ctx, string $day): array
    {
        $start = $ctx->weekStartOf($day);
        $end = Dates::shift($start, 6);
        $dates = Dates::range($start, $end);
        $today = $ctx->today;

        $plan = MealPlan::query()->where('week_start', $start)->with(['staples', 'cookings', 'entries'])->first();
        $log = DayLog::load($start, $end);
        $costing = PlanCosting::load([
            ...($plan?->cookings->pluck('recipe_id')->all() ?? []),
            ...($plan?->entries->pluck('recipe_id')->all() ?? []),
            ...MealPlanWish::query()->whereNotNull('recipe_id')->pluck('recipe_id')->all(),
        ]);

        $dayTotals = [];
        $totals = [];
        $unparsed = [];
        foreach ($dates as $d) {
            $dayTotals[$d] = $log->day($d);
            $totals[$d] = $dayTotals[$d]['logged'] ? $dayTotals[$d]['totals'] : [];
            $unparsed[$d] = $dayTotals[$d]['unparsed'];
        }
        $goals = new Goals($ctx);
        $targets = $goals->targets($dates, $totals, $unparsed);
        $training = [];
        foreach ($goals->activities($start, $end) as $a) {
            $training[$a['local_date']][] = array_diff_key($a, ['local_date' => 1, 'elapsed_time_s' => 1]);
        }

        $entries = $plan?->entries ?? new EloquentCollection;
        $cooks = ($plan?->cookings ?? new EloquentCollection)->keyBy('id');
        $staples = ($plan?->staples ?? new EloquentCollection)->keyBy('id');
        $entryIds = $entries->map(fn (MealPlanEntry $e) => (int) $e->getKey())->all();
        $linked = [];
        if ($entryIds !== []) {
            foreach (Meal::query()->whereIn('meal_plan_entry_id', $entryIds)->get(['id', 'meal_plan_entry_id', 'plan_match', 'local_date', 'slot']) as $m) {
                $linked[(int) $m->meal_plan_entry_id][] = $m;
            }
        }

        // status per entry, then the weakest rung: on a day that is over, a meal in the slot that
        // answers no entry is "something else" for the first unanswered entry of that slot
        $status = [];
        foreach ($entries as $e) {
            $status[$e->getKey()] = self::status($e, $linked[$e->getKey()] ?? [], $today);
        }
        $inferred = [];
        $groups = [];
        foreach ($entries as $e) {
            $d = $e->local_date->format('Y-m-d');
            if ($d < $today) {
                $groups[$d.'|'.$e->slot?->value][] = $e;
            }
        }
        foreach ($groups as $key => $rows) {
            [$d, $slot] = explode('|', $key);
            $loose = array_values(array_filter($log->meals($d), fn (Meal $m) => $m->slot?->value === $slot && $m->meal_plan_entry_id === null));
            $waiting = array_values(array_filter($rows, fn (MealPlanEntry $e) => $status[$e->getKey()][0] === 'unlogged'));
            foreach ($waiting as $i => $e) {
                if (! isset($loose[$i])) {
                    break;
                }
                $status[$e->getKey()] = ['swapped', [$loose[$i]]];
                $inferred[$e->getKey()] = true;
            }
        }

        // entries as the screen draws them
        $out = [];
        foreach ($entries as $e) {
            $cook = $e->meal_plan_cooking_id !== null ? $cooks->get($e->meal_plan_cooking_id) : null;
            $staple = $e->meal_plan_staple_id !== null ? $staples->get($e->meal_plan_staple_id) : null;
            $cost = $costing->entry($e, $cook, $staple);
            $recipeId = $e->source_kind?->value === 'cook' ? $cook?->recipe_id : $e->recipe_id;
            $info = $e->info;
            if ($info === null && $staple?->sentence) {
                $info = $staple->sentence;
            }
            [$st, $answering] = $status[$e->getKey()];
            $out[$e->getKey()] = [
                'id' => $e->getKey(),
                'entry_key' => $e->entry_key,
                'client_id' => $e->client_id,
                'date' => $e->local_date->format('Y-m-d'),
                'slot' => $e->slot?->value,
                'n' => $e->n,
                'title' => $e->title,
                'info' => $info,
                'sentence' => $e->sentence,
                'source' => [
                    'kind' => $e->source_kind?->value,
                    'key' => $e->source_key,
                    'name' => $cook?->name ?? $staple?->name ?? $costing->recipe($recipeId === null ? null : (int) $recipeId)['name'] ?? null,
                    'cooking_id' => $e->meal_plan_cooking_id,
                    'staple_id' => $e->meal_plan_staple_id,
                    'recipe_id' => $recipeId,
                ],
                'servings' => $e->servings,
                'frozen' => $e->frozen,
                'time' => $e->time === null ? null : substr((string) $e->time, 0, 5),
                'drinks' => $e->drinks,
                ...$cost,
                'portion' => null,
                'status' => $st,
                'inferred' => isset($inferred[$e->getKey()]),
                'skipped_at' => $e->skipped_at?->toIso8601String(),
                'meal_ids' => array_map(fn (Meal $m) => $m->getKey(), $answering),
                // the version of the row (PlanWrites::updateEntry answers 409 to an edit against an older one)
                'updated_at' => Stale::stamp($e->updated_at),
            ];
        }

        // cookings: every planned plate in date and slot order, with the running "3/6"
        $cookOut = [];
        $order = array_flip(MealShape::SLOTS);
        foreach ($cooks as $cook) {
            $plates = array_values(array_filter($out, fn ($e) => $e['source']['cooking_id'] === $cook->getKey()));
            usort($plates, fn ($a, $b) => [$a['date'], $order[$a['slot']] ?? 9, $a['n']] <=> [$b['date'], $order[$b['slot']] ?? 9, $b['n']]);
            $running = 0.0;
            $portions = [];
            $warnings = [];
            $until = $cook->fridgeUntil()?->format('Y-m-d');
            foreach ($plates as $p) {
                $running += (float) $p['servings'];
                $out[$p['id']]['portion'] = ['n' => $running, 'of' => $cook->servings];
                $portions[] = ['entry_id' => $p['id'], 'date' => $p['date'], 'slot' => $p['slot'], 'servings' => $p['servings'],
                    'frozen' => $p['frozen'], 'status' => $p['status'], 'n' => $running, 'of' => $cook->servings];
                if ($p['date'] < $cook->local_date->format('Y-m-d')) {
                    $warnings[] = ['code' => 'before_cooking', 'entry_id' => $p['id']];
                }
                if ($until !== null && $p['date'] > $until && ! $p['frozen']) {
                    $warnings[] = ['code' => 'past_fridge_days', 'entry_id' => $p['id'], 'fridge_until' => $until];
                }
            }
            if ($running > $cook->servings + 1e-9) {
                $warnings[] = ['code' => 'over_allocated', 'allocated' => $running, 'servings' => $cook->servings];
            }
            $recipe = $costing->recipe($cook->recipe_id === null ? null : (int) $cook->recipe_id);
            $cookOut[] = [
                'id' => $cook->getKey(),
                'key' => $cook->key,
                'name' => $cook->name,
                'date' => $cook->local_date->format('Y-m-d'),
                'servings' => $cook->servings,
                'fridge_days' => $cook->fridge_days,
                'fridge_until' => $until,
                'recipe' => $recipe === null ? ($cook->recipe_key === null ? null : ['id' => null, 'key' => $cook->recipe_key, 'name' => null])
                    : ['id' => $recipe['id'], 'key' => $recipe['key'], 'name' => $recipe['name'], 'per_serving' => $recipe['per_serving']],
                'labels' => $cook->labels ?? [],
                'portions' => $portions,
                'allocated' => $running,
                'unallocated' => max(0.0, $cook->servings - $running),
                'warnings' => $warnings,
            ];
        }

        // days
        $byDate = [];
        foreach ($out as $e) {
            $byDate[$e['date']][] = $e;
        }
        $days = [];
        foreach ($dates as $d) {
            $rows = $byDate[$d] ?? [];
            usort($rows, fn ($a, $b) => [$order[$a['slot']] ?? 9, $a['n']] <=> [$order[$b['slot']] ?? 9, $b['n']]);
            $days[] = self::day($ctx, $d, $rows, $log, $dayTotals[$d], $targets[$d], $training[$d] ?? [], $plan);
        }

        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($out as $e) {
            $counts[$e['status']]++;
        }
        $notes = MealPlanNote::query()->where(fn ($q) => $q->whereNull('used_in_week')->orWhere('used_in_week', $start))
            ->orderByDesc('created_at')->get()
            ->map(fn (MealPlanNote $n) => ['id' => $n->getKey(), 'text' => $n->text, 'used_in_week' => $n->used_in_week?->format('Y-m-d'),
                'created_at' => $n->created_at?->toIso8601String()])->values()->all();
        $wishes = self::wishes($costing, $start);
        $stapleOut = $staples->values()->map(function ($s) use ($costing) {
            $read = $costing->pantry()->readSentence($s->sentence);

            return [
                'id' => $s->getKey(), 'key' => $s->key, 'name' => $s->name, 'sentence' => $s->sentence,
                'kcal' => $read['totals'] !== null && $read['totals']['kcal'] !== null ? Num::roundInt($read['totals']['kcal']) : $s->kcal,
                'kcal_range' => $s->kcal_min !== null && $s->kcal_max !== null ? [$s->kcal_min, $s->kcal_max] : null,
                'kcal_estimate' => $read['totals'] === null && $s->kcal_estimate,
                'macros' => $read['totals'] === null ? null : array_intersect_key($read['totals'], array_flip(Totals::MACROS)),
                'unresolved' => $read['unresolved'],
            ];
        })->all();

        return [
            'today' => $today,
            'date' => $day,
            'week_start' => $start,
            'week_end' => $end,
            'prev_week' => Dates::shift($start, -7),
            'next_week' => Dates::shift($start, 7),
            'is_current_week' => $today >= $start && $today <= $end,
            'has_plan' => $plan !== null,
            'plan' => $plan === null ? null : [
                'id' => $plan->getKey(),
                'title' => $plan->title,
                'lede' => $plan->lede,
                'status' => $plan->status?->value,
                'source' => $plan->source_md !== null ? 'file' : 'app',
                'sections' => $plan->sections ?? [],
                'parse_errors' => count($plan->parse_errors ?? []),
                'parse_warnings' => count($plan->parse_warnings ?? []),
                'updated_at' => $plan->updated_at?->toIso8601String(),
            ],
            'slots' => MealShape::SLOTS,
            'days' => $days,
            'cookings' => $cookOut,
            'staples' => $stapleOut,
            'counts' => $counts,
            'drinks_planned' => ($drinks = array_filter(array_map(fn ($e) => $e['drinks'], $out), fn ($v) => $v !== null)) === [] ? null : array_sum($drinks),
            'notes' => $notes,
            'wishes' => $wishes,
            'freshness' => $goals->freshness($start, min($end, $today)),
            'caveats' => self::caveats($plan, $days, $out, $wishes, $today, $end),
        ];
    }

    /**
     * The wish list (open wishes, plus those this week's plan used), each costed on read.
     *
     * @return list<array<string, mixed>>
     */
    private static function wishes(PlanCosting $costing, ?string $week = null): array
    {
        return MealPlanWish::query()
            ->where(fn ($q) => $week === null ? $q->whereNull('used_in_week') : $q->whereNull('used_in_week')->orWhere('used_in_week', $week))
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (MealPlanWish $w) => $costing->wish($w))->values()->all();
    }

    /**
     * @param  list<Meal>  $linked
     * @return array{0: string, 1: list<Meal>}
     */
    private static function status(MealPlanEntry $e, array $linked, string $today): array
    {
        $eaten = array_values(array_filter($linked, fn (Meal $m) => $m->plan_match !== false));
        if ($eaten !== []) {
            return ['eaten', $eaten];
        }
        if ($linked !== []) {
            return ['swapped', $linked];
        }
        if ($e->skipped_at !== null) {
            return ['skipped', []];
        }

        return [$e->local_date->format('Y-m-d') >= $today ? 'open' : 'unlogged', []];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the day's entries
     * @param  array<string, mixed>  $dayTotals
     * @param  array<string, mixed>  $target
     * @param  list<array<string, mixed>>  $training
     * @return array<string, mixed>
     */
    private static function day(Context $ctx, string $d, array $rows, DayLog $log, array $dayTotals, array $target, array $training, ?MealPlan $plan): array
    {
        $future = $d > $ctx->today;
        $baseKcal = $target['base']['kcal'] === null ? null : (int) $target['base']['kcal'] + (int) $target['adjustment_kcal'];
        $points = array_values(array_filter(array_map(fn ($e) => $e['kcal'], array_filter($rows, fn ($e) => $e['kcal_range'] === null)), fn ($v) => $v !== null));
        $ranges = array_values(array_filter(array_map(fn ($e) => $e['kcal_range'], $rows)));
        $unknown = array_filter($rows, fn ($e) => $e['kcal'] === null && $e['kcal_range'] === null);
        $planned = $points === [] && $ranges === [] ? null
            : Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => ($r[0] + $r[1]) / 2, $ranges)));
        $costed = array_filter($rows, fn ($e) => $e['macros'] !== null);
        $plannedMacros = $costed === [] ? null : array_map(
            fn ($m) => Num::round(array_sum(array_map(fn ($e) => $e['macros'][$m], $costed)), 1),
            array_combine(Totals::MACROS, Totals::MACROS),
        );

        $order = array_flip(MealShape::SLOTS);
        $answered = [];
        foreach ($rows as $e) {
            if (in_array($e['status'], ['eaten', 'swapped'], true)) {
                $answered[] = $order[$e['slot']];
            }
        }
        foreach ($log->meals($d) as $m) {
            if ($m->slot !== null) {
                $answered[] = $order[$m->slot->value];
            }
        }
        $next = null;
        if ($d >= $ctx->today) {
            $cutoff = $answered === [] ? -1 : max($answered);
            foreach ($rows as $e) {
                if ($e['status'] === 'open' && $order[$e['slot']] >= $cutoff) {
                    $next = $e['id'];
                    break;
                }
            }
        }

        $aimKcal = $future ? $baseKcal : $target['kcal'];
        $macroGoal = $target['macros'];
        $logged = $dayTotals['logged'];
        $eatenMacros = null;
        if ($logged && ! $dayTotals['floor'] && ! in_array(null, array_intersect_key($dayTotals['totals'], array_flip(Totals::MACROS)), true)) {
            $eatenMacros = array_intersect_key($dayTotals['totals'], array_flip(Totals::MACROS));
        }

        $slots = [];
        foreach ($log->slots($d) as $s) {
            $slotEntries = $s['slot'] === null ? [] : array_values(array_filter($rows, fn ($e) => $e['slot'] === $s['slot']));
            $slots[] = self::slotBlock($s, $slotEntries);
        }

        return [
            'date' => $d,
            'is_today' => $d === $ctx->today,
            'is_past' => $d < $ctx->today,
            'is_future' => $future,
            'context' => is_array($plan?->days) ? ($plan->days[$d] ?? null) : null,
            'training' => $training,
            'goal_kcal' => $future ? null : $target['kcal'],
            'goal_low' => $future ? null : ($target['base']['low'] === null ? null : (int) $target['base']['low'] + (int) $target['adjustment_kcal'] + (int) round((float) ($target['training']['kcal'] ?? 0))),
            'goal_high' => $future ? null : ($target['base']['high'] === null ? null : (int) $target['base']['high'] + (int) $target['adjustment_kcal'] + (int) round((float) ($target['training']['kcal'] ?? 0))),
            'goal_note' => $future ? 'future_base_only' : $target['not_computable'],
            'base_kcal' => $baseKcal,
            'macro_targets' => $aimKcal === null || ($macroGoal['reason'] ?? null) === 'no_macro_goal' ? null
                : ($future ? self::macroAims($target, $baseKcal) : array_intersect_key($macroGoal, array_flip(Totals::MACROS))),
            'logged' => $logged,
            'eaten_kcal' => $logged && $dayTotals['totals']['kcal'] !== null ? Num::roundInt($dayTotals['totals']['kcal']) : null,
            'eaten_floor' => $dayTotals['floor'],
            'eaten_macros' => $eatenMacros,
            'unparsed' => $dayTotals['unparsed'],
            'planned_kcal' => $planned,
            'planned_kcal_partial' => $unknown !== [] && $planned !== null,
            'planned_kcal_range' => $ranges === [] ? null : [
                Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => $r[0], $ranges))),
                Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => $r[1], $ranges))),
            ],
            'planned_macros' => $plannedMacros,
            'planned_macros_missing' => count($rows) - count($costed),
            'next_entry' => $next,
            'entries' => $rows,
            'slots' => $slots,
            'meals' => array_map(fn (Meal $m) => $log->shape($m), $log->meals($d)),
            'drinks_planned' => ($dr = array_filter(array_map(fn ($e) => $e['drinks'], $rows), fn ($v) => $v !== null)) === [] ? null : array_sum($dr),
        ];
    }

    /**
     * The macro goals of a day still ahead, from its base (the same rule as goal_kcal).
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>|null
     */
    private static function macroAims(array $target, ?int $kcal): ?array
    {
        $m = $target['macros'];
        if ($kcal === null || $target['kcal'] === null || ($m['reason'] ?? null) !== null) {
            return null;
        }
        if (($m['mode'] ?? 'g_per_kg') === 'g_per_kg') {
            // protein and fat are anchored to the body, carbohydrate is what the base leaves
            $carb = max(0, Num::roundInt(($kcal - $m['protein_g'] * 4 - $m['fat_g'] * 9) / 4));

            return ['protein_g' => $m['protein_g'], 'carb_g' => $carb, 'fat_g' => $m['fat_g']];
        }
        $scale = $kcal / max(1, $target['kcal']);

        return ['protein_g' => Num::roundInt($m['protein_g'] * $scale), 'carb_g' => Num::roundInt($m['carb_g'] * $scale), 'fat_g' => Num::roundInt($m['fat_g'] * $scale)];
    }

    /**
     * One meal of the day, the plan against the log: `planned` sums the
     * slot's entries (a range counts its midpoint in kcal and keeps both ends; macros over the
     * entries that could be costed, `macros_missing` the rest); `eaten` sums the meals logged into
     * the slot (`pending` waiting, then kcal is a floor and macros null); `delta` only when both
     * sides are whole numbers.
     *
     * @param  array<string, mixed>  $s  DayLog::slots row
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private static function slotBlock(array $s, array $entries): array
    {
        $points = array_values(array_filter(array_map(fn ($e) => $e['kcal_range'] === null ? $e['kcal'] : null, $entries), fn ($v) => $v !== null));
        $ranges = array_values(array_filter(array_map(fn ($e) => $e['kcal_range'], $entries)));
        $plannedKcal = $points === [] && $ranges === [] ? null
            : Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => ($r[0] + $r[1]) / 2, $ranges)));
        $range = $ranges === [] ? null : [
            Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => $r[0], $ranges))),
            Num::roundInt(array_sum($points) + array_sum(array_map(fn ($r) => $r[1], $ranges))),
        ];
        $costed = array_values(array_filter($entries, fn ($e) => $e['macros'] !== null));
        $plannedMacros = $costed === [] ? null : array_map(
            fn ($m) => Num::round(array_sum(array_map(fn ($e) => $e['macros'][$m], $costed)), 1),
            array_combine(Totals::MACROS, Totals::MACROS),
        );
        $planned = $entries === [] ? null : [
            'kcal' => $plannedKcal, 'kcal_range' => $range, 'macros' => $plannedMacros,
            'macros_missing' => count($entries) - count($costed), 'entries' => array_map(fn ($e) => $e['id'], $entries),
        ];

        $eaten = null;
        if ($s['logged']) {
            $kcal = $s['totals']['kcal'];
            $macros = null;
            if (! $s['floor'] && $kcal !== null) {
                $macros = array_intersect_key($s['totals'], array_flip(Totals::MACROS));
            }
            $eaten = ['kcal' => $kcal === null ? null : Num::roundInt($kcal), 'macros' => $macros, 'pending' => $s['unparsed'], 'meals' => $s['meal_ids']];
        }

        $delta = null;
        $deltaRange = null;
        if ($planned !== null && $eaten !== null && $eaten['kcal'] !== null && $eaten['pending'] === 0) {
            if ($range !== null) {
                $deltaRange = [$eaten['kcal'] - $range[1], $eaten['kcal'] - $range[0]];
            } elseif ($plannedKcal !== null) {
                $dm = null;
                if ($plannedMacros !== null && $eaten['macros'] !== null && $planned['macros_missing'] === 0
                    && ! in_array(null, $eaten['macros'], true)) {
                    $dm = array_map(fn ($m) => Num::round($eaten['macros'][$m] - $plannedMacros[$m], 1), array_combine(Totals::MACROS, Totals::MACROS));
                }
                $delta = ['kcal' => $eaten['kcal'] - $plannedKcal, 'macros' => $dm];
            }
        }

        return [
            'slot' => $s['slot'],
            'planned' => $planned,
            'eaten' => $eaten,
            'delta' => $delta,
            'delta_kcal_range' => $deltaRange,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @param  array<int, array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>  $wishes
     * @return list<string>
     */
    private static function caveats(?MealPlan $plan, array $days, array $entries, array $wishes, string $today, string $end): array
    {
        $out = [];
        if ($plan === null) {
            $out[] = 'no_plan';
        } else {
            if (count($plan->parse_errors ?? []) > 0) {
                $out[] = 'plan_lines_unread';
            }
        }
        foreach ($days as $d) {
            if ($d['planned_kcal_range'] !== null) {
                $out[] = 'range_counts_midpoint';
            }
            if ($d['planned_kcal_partial']) {
                $out[] = 'planned_kcal_floor';
            }
            if ($d['planned_macros'] !== null && $d['planned_macros_missing'] > 0) {
                $out[] = 'planned_macros_partial';
            }
            foreach ($d['meals'] as $m) {
                if ($m['slot'] === null) {
                    $out[] = 'meals_without_slot';
                }
            }
        }
        if ($end > $today) {
            $out[] = 'future_goal_unknown';
        }
        foreach ($entries as $e) {
            if ($e['status'] === 'unlogged') {
                $out[] = 'unlogged_is_not_missed';
            }
            if ($e['inferred']) {
                $out[] = 'swap_inferred';
            }
        }
        foreach ($wishes as $w) {
            if ($w['kcal'] === null && $w['used_in_week'] === null) {
                $out[] = 'wishes_uncosted';
            }
        }

        return array_values(array_unique($out));
    }
}
