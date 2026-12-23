<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Proposals;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Models\AiRunToken;
use App\Models\PlanSession;
use App\Models\TrainingPlan;

/**
 * Propose a change to the training plan: stored as a PlanProposal (kind training_plan) with the
 * exact diff - each touched session's current values read from the database ("before") beside the
 * proposed ones ("after"). Never applied here.
 */
final class ProposePlanChangeTool extends McpTool
{
    private const FIELDS = ['date', 'sport_type', 'dose', 'load_planned', 'title', 'prescription_md', 'is_key', 'skip_reason'];

    protected string $name = 'propose_plan_change';

    protected string $title = 'Propose a training plan change';

    protected string $description = <<<'TXT'
        Propose a change to a training plan the athlete already has (a whole new plan is propose_training_plan). NOTHING CHANGES: the proposal is stored and shown in the app, where the athlete accepts or rejects it. Use it only after you have explained the change in words and named its trade-off (what the change buys, what it gives up and roughly for how long) - the trade-off is the athlete's decision. Send summary (one or two sentences in the athlete's language), why (citing the numbers you read), gives_up (the cost), plan_id (default: the plan covering today) and changes: [{op: move (session_id + date), change (session_id + any of dose, load_planned, title, prescription_md, sport_type, is_key), add (date, sport_type, dose, load_planned?, title, prescription_md?, is_key?), remove (session_id), skip (session_id + skip_reason travel|illness|injury|work|choice|weather|other)}]. Session ids come from the plan tool. A day before today is never changed. load_planned null means "not costed", never 0. The answer is the stored proposal with each session's current values beside the proposed ones; a newer proposal from this conversation replaces an older pending one.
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
            'plan_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The plan (default the one covering today).'],
            'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'What changes, in the athlete\'s language.'],
            'why' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'Why, with the numbers.'],
            'gives_up' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'What the change costs: the trade-off the athlete chooses.'],
            'changes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['op'], 'properties' => [
                'op' => ['type' => 'string', 'enum' => ['move', 'change', 'add', 'remove', 'skip']],
                'session_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A planned session (move, change, remove, skip).'],
                'date' => Args::DATE + ['description' => 'move: the new day; add: the day.'],
                'sport_type' => ['type' => 'string', 'maxLength' => 48, 'description' => 'Strava sport_type verbatim, or Rest.'],
                'dose' => ['type' => 'string', 'maxLength' => 32, 'description' => 'As the plan writes it: 13km, 6-8km, <=8km, 90min.'],
                'load_planned' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 2000, 'description' => 'Planned load; null = not costed.'],
                'title' => ['type' => 'string', 'maxLength' => 255],
                'prescription_md' => ['type' => 'string', 'maxLength' => 4000],
                'is_key' => ['type' => 'boolean'],
                'skip_reason' => ['type' => 'string', 'enum' => ['travel', 'illness', 'injury', 'work', 'choice', 'weather', 'other']],
            ]]],
        ];
    }

    protected function required(): array
    {
        return ['summary', 'why', 'gives_up', 'changes'];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $plan = isset($args['plan_id'])
            ? TrainingPlan::query()->find((int) $args['plan_id'])
            // of the plans covering today, one stored as active or upcoming is the one in force
            // (TrainingPlan::statusOn reads both as active between the plan's dates)
            : TrainingPlan::query()->where('start_date', '<=', $ctx->today)->where('end_date', '>=', $ctx->today)
                ->orderByRaw("case when status in ('active', 'upcoming') then 0 else 1 end")->orderByDesc('start_date')->first();
        if ($plan === null) {
            throw ToolError::of('not_found', isset($args['plan_id']) ? 'No plan with that id for this athlete.' : 'No plan covers today. Pass plan_id for another plan on file (see the plan tool); when the athlete has no plan and wants one, draft it with propose_training_plan.');
        }

        $changes = [];
        foreach (array_values($args['changes']) as $i => $c) {
            $op = $c['op'];
            $after = array_intersect_key($c, array_flip(self::FIELDS));
            foreach (['date'] as $d) {
                if (isset($after[$d])) {
                    Args::date($after[$d], "changes[{$i}].{$d}");
                }
            }
            $before = null;
            if ($op !== 'add') {
                if (! isset($c['session_id'])) {
                    throw ToolError::of('invalid_arguments', "changes[{$i}] ({$op}) needs session_id.");
                }
                $session = PlanSession::query()->where('training_plan_id', $plan->getKey())->find((int) $c['session_id']);
                if ($session === null) {
                    throw ToolError::of('not_found', "changes[{$i}].session_id is not a session of this plan (see the plan tool).");
                }
                if ($session->local_date->format('Y-m-d') < $ctx->today) {
                    throw ToolError::of('day_is_over', "changes[{$i}]: a session on a day that is over is never changed.");
                }
                $before = self::sessionValues($session);
            }
            $need = match ($op) {
                'move' => ['date'],
                'add' => ['date', 'sport_type'],
                'skip' => ['skip_reason'],
                'change' => [],
                'remove' => [],
            };
            foreach ($need as $field) {
                if (! isset($after[$field])) {
                    throw ToolError::of('invalid_arguments', "changes[{$i}] ({$op}) needs {$field}.");
                }
            }
            if ($op === 'change' && $after === []) {
                throw ToolError::of('invalid_arguments', "changes[{$i}] (change) changes nothing.");
            }
            if (isset($after['date']) && $after['date'] < $ctx->today) {
                throw ToolError::of('day_is_over', "changes[{$i}]: nothing is planned onto a day that is over.");
            }
            $changes[] = ['op' => $op, 'session_id' => $c['session_id'] ?? null, 'before' => $before, 'after' => $op === 'remove' ? null : $after];
        }

        return Proposals::store($run, 'training_plan', (int) $plan->getKey(), null, (string) $args['summary'], [
            'plan_id' => (int) $plan->getKey(),
            'plan_title' => $plan->title,
            'why' => $args['why'],
            'gives_up' => $args['gives_up'],
            'changes' => $changes,
        ]);
    }

    /** @return array<string, mixed> */
    private static function sessionValues(PlanSession $s): array
    {
        return [
            'date' => $s->local_date->format('Y-m-d'),
            'sport_type' => $s->sport_type,
            'dose' => $s->dose_text,
            'load_planned' => $s->load_planned,
            'title' => $s->title,
            'prescription_md' => $s->prescription_md,
            'is_key' => (bool) $s->is_key,
            'skip_reason' => $s->skip_reason?->value,
        ];
    }
}
