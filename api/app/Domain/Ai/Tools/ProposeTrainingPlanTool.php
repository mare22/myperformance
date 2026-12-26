<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\PlanDraft;
use App\Domain\Ai\Proposals;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Models\AiRunToken;
use App\Models\Enums\ProposalStatus;
use App\Models\PlanProposal;

/**
 * Draft a whole training plan: stored as a proposal that is printed whole in the chat, where the
 * athlete accepts it or writes what to change. No plan is made here (PlanDraft, ProposalDecisions).
 * The draft is checked as the plan it would become before it is stored, so what the athlete is
 * shown is something accepting it can write.
 */
final class ProposeTrainingPlanTool extends McpTool
{
    protected string $name = 'propose_training_plan';

    protected string $title = 'Draft a training plan';

    protected string $description = <<<'TXT'
        Draft a whole training plan for the athlete: the way to give them a plan when they have none, or a new block. NOTHING IS SAVED TO THEIR PLAN: the app prints the whole draft in the chat, a row a week with every day's session, and they accept it or write to you what to change. Never write a plan, or its weeks, as text in the answer. Send title, start_date (today or later), end_date (the race day, or the last day), race_id (the goal race, from athlete_profile), summary (two sentences: the shape of the plan), why (two or three sentences: the numbers it is built on), gives_up (one or two sentences: its cost, honestly) and weeks: EVERY calendar week from start_date to end_date, each once, as {date: any day of that week, kind, title: two to four words that name the week, purpose: one sentence, load_target_min/max, sessions}. A session is {date, sport_type: Strava's spelling (Run, TrailRun, Hike, WeightTraining...), dose: 8km | 6-8km | <=8km | 60min | 1.5h (a decimal point, no spaces), load_planned: your estimate in the app's load units, or left out when you do not cost it (never 0), is_key, start_time HH:MM, text}. text is what to do, in the athlete's language; its FIRST SENTENCE is the session's name on the plan ("Dugo trčanje. Lagano po brdima, oko 900 m uspona."). Repetitions are written "Tempo: 3 × 12 min na pulsu 160-170, između 3 min lagano." so the app reads them as workout steps. Days without a session are rest days: leave them out. Put the race itself on its day.
        To CHANGE a draft (the athlete wrote what they want different), read it with plan_draft, then send base_proposal_id with summary (what changed), why, gives_up and only the weeks that change, each with ALL of its sessions; the other weeks stay as they are. The new version is printed whole again in place of the old one. Afterwards write at most two short sentences: summary, why and gives_up already stand beside the plan, so do not repeat them or its weeks.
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
        $load = ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 5000];

        return [
            'base_proposal_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A waiting draft this one is a new version of; everything not sent stays as in that draft.'],
            'title' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 100, 'description' => 'The plan\'s name, in the athlete\'s language. Required without base_proposal_id.'],
            'start_date' => Args::DATE + ['description' => 'First day, today or later. Required without base_proposal_id.'],
            'end_date' => Args::DATE + ['description' => 'Last day (the race day for a race). Required without base_proposal_id.'],
            'race_id' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'The goal race on file, if there is one.'],
            'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'The plan in two sentences; for a new version, what changed.'],
            'why' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'Why this plan, with the numbers and their dates.'],
            'gives_up' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'What the plan costs or does not solve.'],
            'weeks' => ['type' => 'array', 'maxItems' => PlanDraft::MAX_WEEKS, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['date', 'sessions'], 'properties' => [
                'date' => Args::DATE + ['description' => 'Any day of the week.'],
                'kind' => ['type' => ['string', 'null'], 'enum' => [...TrainingPlanFile::KINDS, null]],
                'title' => ['type' => ['string', 'null'], 'maxLength' => 80],
                'purpose' => ['type' => ['string', 'null'], 'maxLength' => 300, 'description' => 'One sentence: what the week is for.'],
                'load_target_min' => $load,
                'load_target_max' => $load,
                'sessions' => ['type' => 'array', 'maxItems' => 7 * PlanDraft::MAX_DAY_SESSIONS, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['date', 'sport_type', 'text'], 'properties' => [
                    'date' => Args::DATE,
                    'sport_type' => ['type' => 'string', 'pattern' => PlanDraft::SPORT],
                    'dose' => ['type' => ['string', 'null'], 'pattern' => PlanDraft::DOSE],
                    'load_planned' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 2000],
                    'is_key' => ['type' => 'boolean'],
                    'start_time' => ['type' => ['string', 'null'], 'pattern' => PlanDraft::TIME],
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => PlanDraft::MAX_TEXT],
                ]]],
            ]]],
        ];
    }

    protected function required(): array
    {
        return ['summary', 'why', 'gives_up'];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $base = null;
        $version = 1;
        if (isset($args['base_proposal_id'])) {
            // locked: an acceptance under way is seen, so a plan already made is not drafted again
            $from = PlanProposal::query()->whereKey((int) $args['base_proposal_id'])->lockForUpdate()->first();
            if ($from === null || ! PlanDraft::in($from)) {
                throw ToolError::of('not_found', 'No plan draft with that id for this athlete (see plan_draft).');
            }
            if ($from->status === ProposalStatus::Accepted) {
                throw ToolError::of('already_accepted', 'The athlete accepted that draft: it is their plan now. Read it with plan and change it with propose_plan_change.');
            }
            $base = $from->payload['draft'];
            $version = (int) ($from->payload['draft_version'] ?? 1) + 1;
        } else {
            foreach (['title', 'start_date', 'end_date', 'weeks'] as $key) {
                if (! isset($args[$key])) {
                    throw ToolError::of('invalid_arguments', "arguments.{$key} is required for a new draft.");
                }
            }
        }
        $payload = [
            'draft_version' => $version,
            'why' => $args['why'],
            'gives_up' => $args['gives_up'],
            'draft' => PlanDraft::make($ctx, $args, $base),
        ];

        $check = PlanDraft::check($ctx, $payload);
        if ($check['refused'] !== null) {
            throw ToolError::of('invalid_plan', 'The app cannot read this as a plan; nothing was stored. Correct it and send it again.', [
                'refused' => $check['refused'],
                'notes' => array_slice(array_map(fn (array $n) => ['code' => $n['code'], 'note' => $n['note'], 'text' => $n['text']], $check['notes']), 0, 12),
            ]);
        }

        $stored = Proposals::store($run, 'training_plan', null, null, (string) $args['summary'], $payload);
        // the model wrote the weeks a moment ago: a count says they arrived, the whole would only cost tokens
        unset($stored['payload']);

        return $stored + [
            'weeks' => $check['plan']['weeks'],
            'sessions' => $check['plan']['sessions'],
            'rest_days' => $check['plan']['rest_days'],
            // other plans in force on the same days: both stay on file, and the athlete is told
            'overlaps' => $check['overlaps'],
        ];
    }
}
