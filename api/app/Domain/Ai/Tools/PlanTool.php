<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Plans\Payloads\PlanPayload;
use App\Models\AiRunToken;
use App\Models\Enums\PlanStatus;
use App\Models\PlanWeek;
use App\Models\TrainingPlan;

/**
 * The Plan screen's twin (GET /api/v1/plan, PlanPayload): the plans on file, the plan covering a
 * date (or named by id) with today in full, the selected week (purpose, notes, every session with
 * what was asked, what happened, its status and its ratio with basis and direction, the days, the
 * counts), every week's summary, the block, the next session, the goal race countdown and the Tier
 * C projection; one prose section on request. Plan against actual is the screen's own matching -
 * counts and per-session ratios, never an adherence percentage. Nothing is recomputed here.
 */
final class PlanTool extends McpTool
{
    protected string $name = 'plan';

    protected string $title = 'Training plan';

    protected string $description = <<<'TXT'
        The athlete's training plan exactly as the Plan screen shows it. Returns the plans on file and, for the plan covering `date` (default today; or plan_id): focus (which day is today in the plan, or before_plan/after_plan/between_weeks), today_block (today's sessions in full), the selected week (the week containing date, or week_index) with its purpose line, notes, every session (what was asked: sport, dose, planned load - null means the author declined to cost it, NOT zero -, key, ceiling, flex days, prescription; what happened: actual distance/time/load and the linked activities; status done/moved/skipped/missed/unknown/pending, plus honoured/deviation on rest days; ratio actual/planned with basis distance|duration|load and direction on|over|under|within - a ceiling never reads under; skip reason), the seven days with planned vs actual sums (floors when a load is a dash) and the counts (training sessions are the denominator: "4 of 6 done"), every week's summary (kind build/deload/peak/taper/race/recovery, planned and actual km/load, counts, load against its target band once the week is over), the block, next_session, goal_race with its countdown, and a Tier C fitness projection over the plan's own loads (a description, never a verdict). section=<title or number> returns one prose section verbatim (race protocol, nutrition, what the plan gives up). Report counts and per-session facts - NEVER an adherence percentage, never "missed" for a session the payload calls unknown (the watch has not synced), and the plan is guidance the athlete adjusts by feel: describe, never scold. To change the plan, propose it (propose_plan_change); the athlete accepts it.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [
            'date' => Args::DATE + ['description' => 'A day the plan covers (default today); also picks the week sent in full.'],
            'plan_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A plan by id (from plans[]), instead of by date.'],
            'week_index' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 200, 'description' => 'Which week to send in full (default the week containing date).'],
            'section' => ['type' => 'string', 'maxLength' => 200, 'description' => 'One prose section, by its number in sections[] or its title.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $date = Args::date($args['date'] ?? null, 'date') ?? $ctx->today;
        $plans = TrainingPlan::query()->orderByDesc('start_date')->get();

        if (isset($args['plan_id'])) {
            $plan = $plans->firstWhere('id', (int) $args['plan_id']);
            if ($plan === null) {
                throw ToolError::of('not_found', 'No plan with that id for this athlete (see plans[] without plan_id).');
            }
        } else {
            $covering = $plans->filter(fn (TrainingPlan $p) => $p->start_date->format('Y-m-d') <= $date && $p->end_date->format('Y-m-d') >= $date);
            // of the plans covering that day, the one in force on it (not a draft, not archived)
            $plan = $covering->first(fn (TrainingPlan $p) => $p->statusOn($date) === PlanStatus::Active) ?? $covering->first();
        }

        $list = $plans->map(fn (TrainingPlan $p) => [
            'id' => (int) $p->getKey(), 'title' => $p->title, 'start_date' => $p->start_date->format('Y-m-d'),
            'end_date' => $p->end_date->format('Y-m-d'), 'status' => $p->statusOn($ctx->today)->value, 'race_id' => $p->race_id,
        ])->values()->all();
        if ($plan === null) {
            return ['today' => $ctx->today, 'date' => $date, 'plans' => $list, 'plan' => null,
                'reason' => $plans->isEmpty() ? 'no_plans' : 'no_plan_covers_date', 'caveats' => ['no_adherence_percentage']];
        }

        $query = ['plan' => (string) $plan->getKey()];
        if (isset($args['week_index'])) {
            if (! PlanWeek::query()->where('training_plan_id', $plan->getKey())->where('week_index', (int) $args['week_index'])->exists()) {
                throw ToolError::of('not_found', 'That plan has no week with that index (see weeks[]).');
            }
            $query['week'] = (string) $args['week_index'];
        } else {
            $query['date'] = $date;
        }
        $payload = PlanPayload::build($ctx, $query);

        $sections = $payload['plan_sections'];
        $section = null;
        if (isset($args['section'])) {
            $want = mb_strtolower(trim((string) $args['section']));
            foreach ($sections as $s) {
                if ((string) $s['number'] === $want || mb_strtolower(trim((string) ($s['title'] ?? ''))) === $want) {
                    $section = ['number' => $s['number'], 'title' => $s['title'], 'md' => $s['md']];
                    break;
                }
            }
            if ($section === null) {
                throw ToolError::of('not_found', 'No section with that number or title (see sections[]).');
            }
        }

        unset($payload['plan_sections'], $payload['plans'], $payload['vocab']);

        return ['date' => $date, 'plans' => $list] + $payload + [
            'sections' => array_map(fn ($s) => ['number' => $s['number'], 'title' => $s['title'], 'level' => $s['level'],
                'chars' => mb_strlen((string) ($s['md'] ?? ''))], $sections),
            'section' => $section,
        ];
    }
}
