<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Proposals;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Training\Payloads\Dates;
use App\Models\AiRunToken;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\Recipe;

/**
 * Propose a change to the meal plan (Plan ishrane): stored as a PlanProposal (kind meal_plan) with
 * the exact diff - each touched entry's current values read from the database beside the proposed
 * ones. Never applied here; a day that is over is never part of one.
 */
final class ProposeMealPlanChangeTool extends McpTool
{
    private const FIELDS = ['date', 'slot', 'recipe_id', 'sentence', 'title', 'servings', 'time'];

    protected string $name = 'propose_meal_plan_change';

    protected string $title = 'Propose a meal plan change';

    protected string $description = <<<'TXT'
        Propose a change to the athlete's meal plan (Plan ishrane) for a week. NOTHING CHANGES: the proposal is stored and shown in the app, where the athlete accepts or rejects it. Explain it in words first. Send summary (one or two sentences in the athlete's language), why (with the numbers: the day's goal, what is planned), week (any day of it; default this week) and changes: [{op: add (date, slot, recipe_id or sentence, title?, servings?, time?), change (entry_id + any of servings, title, time, recipe_id, sentence, date, slot), remove (entry_id), skip (entry_id)}]. Slots: breakfast, lunch, snack, dinner. Entry ids come from food_week with meal_plan=true; recipe ids from pantry_search. A day that is over is never changed. The answer is the stored proposal with each entry's current values beside the proposed ones.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'week' => Args::DATE + ['description' => 'Any day of the week (default this week).'],
            'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500],
            'why' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
            'changes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['op'], 'properties' => [
                'op' => ['type' => 'string', 'enum' => ['add', 'change', 'remove', 'skip']],
                'entry_id' => ['type' => 'integer', 'minimum' => 1],
                'date' => Args::DATE,
                'slot' => ['type' => 'string', 'enum' => MealShape::SLOTS],
                'recipe_id' => ['type' => 'integer', 'minimum' => 1],
                'sentence' => ['type' => 'string', 'maxLength' => 500, 'description' => 'A dish in words, as the plan writes one.'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'servings' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 20],
                'time' => ['type' => 'string', 'pattern' => '^([01]\d|2[0-3]):[0-5]\d$'],
            ]]],
        ];
    }

    protected function required(): array
    {
        return ['summary', 'why', 'changes'];
    }

    /** A conversation from before the slots had these words still names the old ones, and the model may repeat one. */
    protected function readArguments(array $args): array
    {
        if (is_array($args['changes'] ?? null)) {
            $args['changes'] = array_map(fn (mixed $c) => is_array($c) ? Input::slots($c, ['slot']) : $c, $args['changes']);
        }

        return $args;
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $day = Args::date($args['week'] ?? null, 'week') ?? $ctx->today;
        $weekStart = $ctx->weekStartOf($day);
        $weekEnd = Dates::shift($weekStart, 6);
        $plan = MealPlan::query()->where('week_start', $weekStart)->first();

        $changes = [];
        foreach (array_values($args['changes']) as $i => $c) {
            $op = $c['op'];
            $after = array_intersect_key($c, array_flip(self::FIELDS));
            if (isset($after['date'])) {
                Args::date($after['date'], "changes[{$i}].date");
                if ($after['date'] < $weekStart || $after['date'] > $weekEnd) {
                    throw ToolError::of('invalid_arguments', "changes[{$i}].date is outside the week {$weekStart}..{$weekEnd}.");
                }
                if ($after['date'] < $ctx->today) {
                    throw ToolError::of('day_is_over', "changes[{$i}]: a day that is over is never changed.");
                }
            }
            if (isset($after['recipe_id']) && Recipe::query()->whereKey((int) $after['recipe_id'])->doesntExist()) {
                throw ToolError::of('not_found', "changes[{$i}].recipe_id is not one of the athlete's recipes.");
            }
            $before = null;
            if ($op !== 'add') {
                if (! isset($c['entry_id'])) {
                    throw ToolError::of('invalid_arguments', "changes[{$i}] ({$op}) needs entry_id.");
                }
                $entry = $plan === null ? null : MealPlanEntry::query()->where('meal_plan_id', $plan->getKey())->find((int) $c['entry_id']);
                if ($entry === null) {
                    throw ToolError::of('not_found', "changes[{$i}].entry_id is not an entry of that week's plan (see food_week with meal_plan=true).");
                }
                if ($entry->local_date->format('Y-m-d') < $ctx->today) {
                    throw ToolError::of('day_is_over', "changes[{$i}]: an entry on a day that is over is never changed.");
                }
                $before = [
                    'entry_key' => $entry->entry_key,
                    'date' => $entry->local_date->format('Y-m-d'),
                    'slot' => $entry->slot?->value ?? $entry->slot,
                    'title' => $entry->title,
                    'recipe_id' => $entry->recipe_id,
                    'sentence' => $entry->sentence,
                    'servings' => $entry->servings,
                    'time' => $entry->time === null ? null : substr((string) $entry->time, 0, 5),
                    'kcal' => $entry->kcal,
                    'skipped' => $entry->skipped_at !== null,
                ];
            } else {
                foreach (['date', 'slot'] as $field) {
                    if (! isset($after[$field])) {
                        throw ToolError::of('invalid_arguments', "changes[{$i}] (add) needs {$field}.");
                    }
                }
                if (! isset($after['recipe_id']) && trim((string) ($after['sentence'] ?? '')) === '') {
                    throw ToolError::of('invalid_arguments', "changes[{$i}] (add) needs recipe_id or sentence.");
                }
            }
            if ($op === 'change' && $after === []) {
                throw ToolError::of('invalid_arguments', "changes[{$i}] (change) changes nothing.");
            }
            $changes[] = ['op' => $op, 'entry_id' => $c['entry_id'] ?? null, 'before' => $before,
                'after' => match ($op) {
                    'remove' => null, 'skip' => ['skipped' => true], default => $after
                }];
        }

        return Proposals::store($run, 'meal_plan', null, $plan?->getKey() === null ? null : (int) $plan->getKey(), (string) $args['summary'], [
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
            'meal_plan_id' => $plan?->getKey(),
            'why' => $args['why'],
            'changes' => $changes,
        ]);
    }
}
