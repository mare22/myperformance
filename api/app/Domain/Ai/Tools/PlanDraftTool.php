<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\PlanDraft;
use App\Domain\Ai\ToolError;
use App\Domain\Ai\Tools\Support\Args;
use App\Models\AiRunToken;
use App\Models\PlanProposal;

/**
 * A training plan draft as it stands. A run remembers nothing of the one before, so this is how the
 * coach sees the plan it is asked to change. A long plan with much
 * said about each session is more than a tool may answer: the whole then comes as one line a week,
 * and the weeks to change are read by their dates.
 */
final class PlanDraftTool extends McpTool
{
    protected string $name = 'plan_draft';

    protected string $title = 'Training plan draft';

    protected string $description = <<<'TXT'
        A training plan draft made with propose_training_plan, as it stands now: its title, dates, goal race, every week (kind, title, purpose, load target) and every session, as propose_training_plan takes them. Read it before changing a draft. Default: the draft that waits in this conversation, else the last one decided; or proposal_id. from and to give only the weeks that touch those days. When the whole is too long, weeks_overview has one line a week instead of draft.weeks: read the weeks you change with from and to. first_week_over: it can no longer be accepted as it is; a new version needs a start_date of today or later. status: pending (waiting for the athlete), accepted (it is a plan now: read `plan`, and change it with propose_plan_change), rejected or superseded (a newer version replaced it).
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [
            'proposal_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A draft by its proposal id.'],
            'from' => Args::DATE + ['description' => 'Only weeks that end on this day or later.'],
            'to' => Args::DATE + ['description' => 'Only weeks that start on this day or earlier.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $proposal = isset($args['proposal_id'])
            ? PlanProposal::query()->find((int) $args['proposal_id'])
            // one that was replaced is asked for by its id: the newest may belong to an answer since withdrawn
            : PlanProposal::query()->where('chat_thread_id', $run->chatThreadId())->whereNotNull('payload->draft')->where('status', '!=', 'superseded')
                ->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')->first();
        // "is there one?" has an answer; only an id that names no draft is a mistake
        if ($proposal === null && ! isset($args['proposal_id'])) {
            return ['proposal_id' => null, 'draft' => null, 'note' => 'No plan draft in this conversation. Make one with propose_training_plan.'];
        }
        if ($proposal === null || ! PlanDraft::in($proposal)) {
            throw ToolError::of('not_found', 'No plan draft here. Make one with propose_training_plan.');
        }

        $ctx = $this->context($run);
        $draft = PlanDraft::shown($ctx, $proposal->payload['draft']);
        [$from, $to] = [$args['from'] ?? null, $args['to'] ?? null];
        $weeks = array_values(array_filter($draft['weeks'], fn (array $w) => ($from === null || $w['end_date'] >= $from) && ($to === null || $w['start_date'] <= $to)));
        $result = [
            'proposal_id' => (int) $proposal->getKey(),
            'status' => $proposal->status->value,
            'summary' => $proposal->summary,
            'why' => $proposal->payload['why'] ?? null,
            'gives_up' => $proposal->payload['gives_up'] ?? null,
            'first_week_over' => PlanDraft::isPast($ctx, $draft),
            'draft' => self::compact($draft, $weeks),
        ];
        $size = strlen((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($from === null && $to === null && $size > (int) config('ai.mcp.max_result_bytes', self::MAX_RESULT_BYTES)) {
            unset($result['draft']['weeks']);
            $result['weeks_overview'] = array_map(fn (array $w) => ['date' => $w['start_date'], 'kind' => $w['kind'], 'title' => $w['title'],
                'sessions' => count($w['sessions']), 'distance_m' => $w['distance_m'], 'duration_s' => $w['duration_s']], $weeks);
            $result['note'] = 'The draft is too long to read whole. Read the weeks you change with from and to, a few at a time.';
        }

        return $result;
    }

    protected function tooLargeHint(): string
    {
        return 'Ask for fewer weeks with from and to.';
    }

    /**
     * The draft, with these weeks of it, in propose_training_plan's own arguments, so a week can be
     * sent back as it is read.
     *
     * @param  array<string, mixed>  $draft
     * @param  list<array<string, mixed>>  $weeks
     * @return array<string, mixed>
     */
    private static function compact(array $draft, array $weeks): array
    {
        $only = fn (array $row, array $keys): array => array_intersect_key($row, array_flip($keys));

        return $only($draft, ['title', 'start_date', 'end_date']) + [
            'race_id' => $draft['race']['id'] ?? null,
            'weeks' => array_map(fn (array $week) => ['date' => $week['start_date']]
                + $only($week, ['kind', 'title', 'purpose', 'load_target_min', 'load_target_max'])
                + ['sessions' => array_map(fn (array $s) => $only($s, ['date', 'sport_type', 'dose', 'load_planned', 'is_key', 'start_time', 'text']), $week['sessions'])], $weeks),
        ];
    }
}
