<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\PlanProposal;

/**
 * Storing a change the AI proposes to a training or meal plan (propose_plan_change,
 * propose_meal_plan_change), or a whole new training plan (propose_training_plan: a training_plan
 * proposal with no plan behind it yet, its draft in the payload). A proposal is a row, never an
 * edit: nothing in the plan moves until the user taps Accept, and the code that applies an
 * accepted proposal is not reachable from the MCP server. The diff's "before" side is read from the database by the tool, never taken
 * from the model, so what the user confirms is exact.
 *
 * A newer proposal of the same kind for the same plan from the same conversation supersedes the
 * older pending ones (a revised suggestion replaces the last one). A run may store at most
 * MAX_PER_RUN proposals.
 */
final class Proposals
{
    public const MAX_PER_RUN = 5;

    public const VERSION = 1;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> what the tool answers
     */
    public static function store(McpRun $run, string $kind, ?int $trainingPlanId, ?int $mealPlanId, string $summary, array $payload): array
    {
        $made = PlanProposal::query()->where('ai_job_id', $run->runId())->count();
        if ($made >= self::MAX_PER_RUN) {
            throw ToolError::of('too_many_proposals', 'This answer has proposed enough changes. Describe any further idea in words; the athlete can ask for it.');
        }
        $draft = $kind === 'training_plan' && $trainingPlanId === null;
        $older = PlanProposal::query()
            ->where('kind', $kind)->where('status', 'pending')
            ->when($run->chatThreadId() !== null, fn ($q) => $q->where('chat_thread_id', $run->chatThreadId()), fn ($q) => $q->where('ai_job_id', $run->runId()))
            ->when($trainingPlanId !== null, fn ($q) => $q->where('training_plan_id', $trainingPlanId))
            // a new draft replaces the draft before it, never a change to a plan on file
            ->when($draft, fn ($q) => $q->whereNull('training_plan_id'))
            ->when($mealPlanId !== null, fn ($q) => $q->where('meal_plan_id', $mealPlanId))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $superseded = PlanProposal::query()->whereKey($older)->update(['status' => 'superseded', 'decided_at' => now()]);
        if ($draft) {
            // the draft this one took the place of comes back when its answer is withdrawn
            $payload['replaced'] = $older;
        }

        /** @var PlanProposal $proposal */
        $proposal = PlanProposal::query()->create([
            'kind' => $kind,
            'training_plan_id' => $trainingPlanId,
            'meal_plan_id' => $mealPlanId,
            'chat_thread_id' => $run->chatThreadId(),
            'ai_job_id' => $run->runId(),
            'summary' => $summary,
            'payload' => ['version' => self::VERSION] + $payload,
            'status' => 'pending',
        ]);

        return [
            'proposal_id' => (int) $proposal->getKey(),
            'status' => 'pending',
            'superseded' => $superseded,
            'applied' => false,
            'note' => 'Stored as a proposal. Nothing in the plan changed: the athlete sees it in the app and accepts or rejects it there. Tell them what it changes and what it gives up; never say it is done.',
            'payload' => $proposal->payload,
        ];
    }

    /**
     * An answer is asked again ("Retry"): what it proposed is off the table, and a plan draft it had
     * replaced waits for the athlete again. Without that, a new answer that failed or only talked
     * would leave them with no draft to accept.
     */
    public static function withdraw(int $runId): void
    {
        $made = PlanProposal::query()->where('ai_job_id', $runId)->get();
        PlanProposal::query()->whereKey($made->modelKeys())->where('status', 'pending')
            ->update(['status' => 'superseded', 'decided_at' => now()]);
        $replaced = $made->flatMap(fn (PlanProposal $p) => (array) ($p->payload['replaced'] ?? []))->diff($made->modelKeys());
        PlanProposal::query()->whereKey($replaced->values()->all())->where('status', 'superseded')
            ->update(['status' => 'pending', 'decided_at' => null]);
    }
}
