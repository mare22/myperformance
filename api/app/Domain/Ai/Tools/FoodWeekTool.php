<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Nutrition\Payloads\MealPlanPayload;
use App\Domain\Nutrition\Payloads\StatsPayload;
use App\Models\AiRunToken;

/**
 * Statistika -> Ishrana over a window (StatsPayload), or the Plan ishrane week (MealPlanPayload):
 * the screens' own answers.
 *
 * The whole week of MealPlanPayload repeats every logged meal with its items and every entry with
 * its sources, which on an ordinary week is more than a tool may send (64 KB). So the week comes
 * as a projection of that same payload - nothing recomputed, fields left out - and one day in
 * full on request:
 *
 * - `meal_plan: true`: the week, each day with its goal, planned and eaten numbers, its slots
 *   (planned / eaten / delta, as the screen draws them) and its entries (id, slot, title,
 *   servings, kcal, macros with what they rest on and the lines that did not resolve, status, the
 *   meals that answer it), the meals themselves as ids only;
 *   cookings, staples, counts, wishes, notes, freshness and caveats as they are;
 * - `meal_plan: true, day: <date>`: that day's block exactly as the payload has it (every entry
 *   and every meal with its items), with the week's header.
 */
final class FoodWeekTool extends McpTool
{
    protected string $name = 'food_week';

    protected string $title = 'Food over a window, or the meal plan week';

    protected string $description = <<<'TXT'
        Without meal_plan: eating over a window as Statistika -> Ishrana shows it (default the last 7 days; any range like 14d, 4w, 12w, this-month, or start/end): per day kcal, macros, goal and its range, whether the day is logged, complete or still in progress (a meal waiting makes it a floor); per week means beside the weight mean; the balance over complete days only (with its range and how many days were left out and why - an estimate's error bar is wider than one day's balance, so its sign may be unknown); macro shares; weights (journal weigh-ins and check-ins, a 7-day rolling mean). Unlogged and half-logged days are left out of every mean and counted, never read as fasting.
        With meal_plan=true (the window is then ignored): the Plan ishrane week containing `week` (default this week) instead: each day's goal, planned and eaten per slot, entries (their ids are what propose_meal_plan_change takes) with status eaten/swapped/skipped/open/unlogged (counts only, never a percentage, unlogged is not "missed") - an entry's null kcal or macros is unknown, not zero, and its `unresolved` lists the lines that did not resolve, cookings and their portions, staples, wishes for next week. Logged meals come as ids here: add day=<date> for one day in full (every entry and meal with its items), or read food_day. A week without a plan is the plain food log, not an error.
        TXT;

    /**
     * Entry fields the week view keeps (the rest is in the day view). `macros_basis` and
     * `unresolved` stay: they are why an entry's kcal or macros are null (a line of its sentence
     * the pantry could not read), which the model must see beside the null, never guess.
     */
    private const ENTRY_FIELDS = ['id', 'entry_key', 'slot', 'n', 'title', 'sentence', 'servings', 'frozen', 'time', 'drinks',
        'kcal', 'kcal_range', 'kcal_estimate', 'macros', 'macros_basis', 'unresolved', 'portion', 'status', 'inferred', 'skipped_at', 'meal_ids'];

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        $window = Args::window('7d');

        return $window + [
            'meal_plan' => ['type' => 'boolean', 'description' => 'Send the Plan ishrane week instead of the window (default false).'],
            'week' => Args::DATE + ['description' => 'meal_plan: any day of the week to send (default this week).'],
            'day' => Args::DATE + ['description' => 'meal_plan: send this one day of the week in full (every entry and logged meal) instead of the whole week.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        if (($args['meal_plan'] ?? false) !== true) {
            if (isset($args['day']) || isset($args['week'])) {
                throw ToolError::of('invalid_arguments', '`week` and `day` belong to meal_plan=true.');
            }
            $query = Args::query($args, ['range', 'start', 'end']);
            if (! isset($query['range']) && ! isset($query['start']) && ! isset($query['end'])) {
                $query['range'] = '7d';
            }

            return ['stats' => StatsPayload::build($ctx, $query)];
        }

        $day = Args::date($args['day'] ?? null, 'day');
        $plan = MealPlanPayload::build($ctx, $day ?? Args::date($args['week'] ?? null, 'week') ?? $ctx->today);
        if ($day === null) {
            return ['meal_plan' => self::week($plan)];
        }
        $block = collect($plan['days'])->firstWhere('date', $day);
        if ($block === null) {
            throw ToolError::of('not_found', "No day {$day} in that week.");
        }

        return ['meal_plan' => array_merge(self::header($plan), ['day' => $block, 'freshness' => $plan['freshness'], 'caveats' => $plan['caveats']])];
    }

    protected function tooLargeHint(): string
    {
        return 'With meal_plan=true ask for one day of the week (day=<date>); without it, a shorter range.';
    }

    /**
     * The week of the payload with its days trimmed (see the class comment).
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function week(array $plan): array
    {
        $days = [];
        foreach ($plan['days'] as $d) {
            $days[] = array_merge(array_diff_key($d, ['entries' => 1, 'meals' => 1]), [
                'entries' => array_map(fn (array $e) => array_intersect_key($e, array_flip(self::ENTRY_FIELDS)) + [
                    'source' => array_intersect_key($e['source'] ?? [], array_flip(['kind', 'name', 'cooking_id', 'staple_id', 'recipe_id'])),
                ], $d['entries']),
                'meal_ids' => array_map(fn (array $m) => $m['id'] ?? null, $d['meals']),
            ]);
        }

        return array_merge(self::header($plan), [
            'days' => $days,
            'cookings' => $plan['cookings'],
            'staples' => $plan['staples'],
            'counts' => $plan['counts'],
            'drinks_planned' => $plan['drinks_planned'],
            'notes' => $plan['notes'],
            'wishes' => $plan['wishes'],
            'freshness' => $plan['freshness'],
            'caveats' => $plan['caveats'],
            'detail' => 'Logged meals are ids here; food_week with meal_plan=true and day=<date> sends a day in full.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private static function header(array $plan): array
    {
        return array_intersect_key($plan, array_flip(['today', 'date', 'week_start', 'week_end', 'prev_week', 'next_week', 'is_current_week', 'has_plan', 'plan', 'slots']));
    }
}
