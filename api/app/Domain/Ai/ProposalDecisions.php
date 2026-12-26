<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Domain\Nutrition\Writes\PlanWrites;
use App\Domain\Plans\Writes\PlanImport;
use App\Domain\Plans\Writes\PlanWrites as TrainingPlanWrites;
use App\Domain\Training\Payloads\Context;
use App\Models\ChatMessage;
use App\Models\Enums\ChatRole;
use App\Models\Enums\ProposalStatus;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The athlete's answer to a change the AI proposed: Accept
 * applies it, Reject closes it. The MCP server only stores proposals (App\Domain\Ai\Proposals);
 * this class is reachable from the athlete's own requests only, never from /mcp.
 *
 * Accepting is all or nothing, in one transaction, and only while the plan is as the proposal
 * saw it: every change names its row's values at the time ("before", read from the database by
 * the tool), and if any of those rows changed, is gone, or now lies on a day that is over, the
 * answer is 409 (`stale`, with the changes that no longer match; `day_is_over`) and nothing is
 * applied. Meal plan changes go through the meal plan's own writer (PlanWrites); training plan
 * changes through the plan's (App\Domain\Plans\Writes\PlanWrites), under the plan screen's rules.
 *
 * A whole plan the coach drafted (PlanDraft) is a training_plan proposal with no plan yet;
 * accepting brings it in as a new plan.
 */
final class ProposalDecisions
{
    /**
     * GET /api/v1/ai/proposals?status=pending|accepted|rejected|superseded|all&thread_id=
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    public static function list(User $user, array $query): array
    {
        $data = AiError::validate($query, [
            'status' => ['sometimes', 'string', 'in:pending,accepted,rejected,superseded,all'],
            'thread_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $status = $data['status'] ?? 'pending';
        $rows = PlanProposal::query()
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(isset($data['thread_id']), fn ($q) => $q->where('chat_thread_id', (int) $data['thread_id']))
            ->orderByDesc('id')->limit(100)->get();
        $ctx = Context::for($user);

        return $rows->map(fn (PlanProposal $p) => self::view($p, $ctx))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function view(PlanProposal $p, Context $ctx): array
    {
        $pending = $p->status === ProposalStatus::Pending;
        $problems = $pending ? self::problems($p, $ctx) : [];
        $messageId = $p->ai_job_id === null ? null : ChatMessage::query()->where('ai_job_id', $p->ai_job_id)
            ->where('role', ChatRole::Assistant->value)->value('id');

        return [
            'id' => (int) $p->getKey(),
            'kind' => $p->kind->value,
            'status' => $p->status->value,
            'summary' => $p->summary,
            'payload' => PlanDraft::in($p) ? ['draft' => PlanDraft::shown($ctx, $p->payload['draft'])] + $p->payload : $p->payload,
            'training_plan_id' => $p->training_plan_id === null ? null : (int) $p->training_plan_id,
            'meal_plan_id' => $p->meal_plan_id === null ? null : (int) $p->meal_plan_id,
            'thread_id' => $p->chat_thread_id === null ? null : (int) $p->chat_thread_id,
            'run_id' => $p->ai_job_id === null ? null : (int) $p->ai_job_id,
            'message_id' => $messageId === null ? null : (int) $messageId,
            // pending only: why accepting it right now would be refused (empty = it applies)
            'applicable' => $pending ? $problems === [] : null,
            'problems' => $problems,
            // a waiting draft: the plan it would replace and the plans it would stand beside
            'plan_check' => $pending && $problems === [] && PlanDraft::in($p)
                ? array_intersect_key(PlanDraft::check($ctx, $p->payload), array_flip(['refused', 'replaces', 'overlaps', 'shown'])) : null,
            'created_at' => $p->created_at?->toIso8601String(),
            'decided_at' => $p->decided_at?->toIso8601String(),
            'decision_note' => $p->decision_note,
        ];
    }

    /**
     * POST /api/v1/ai/proposals/{proposal}/accept
     *
     * @return array<string, mixed>
     */
    public static function accept(User $user, PlanProposal $proposal): array
    {
        $ctx = Context::for($user);

        return DB::transaction(function () use ($proposal, $ctx): array {
            /** @var PlanProposal $p */
            $p = PlanProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            if ($p->status !== ProposalStatus::Pending) {
                throw AiError::conflict('not_pending', 'This proposal was '.$p->status->value.' already.', ['status' => $p->status->value]);
            }
            $problems = self::problems($p, $ctx, lock: true);
            if ($problems !== []) {
                $code = collect($problems)->contains(fn ($x) => $x['problem'] === 'day_is_over') ? 'day_is_over' : 'stale';
                throw AiError::conflict($code, 'The plan changed since this was proposed; nothing was applied. Ask the coach again.', ['problems' => $problems]);
            }
            $applied = match (true) {
                PlanDraft::in($p) => self::applyDraft($p, $ctx),
                $p->kind->value === 'training_plan' => self::applyTraining($p, $ctx),
                default => self::applyMealPlan($p, $ctx),
            };
            $p->status = ProposalStatus::Accepted;
            $p->decided_at = now();
            $p->save();

            return ['proposal' => self::view($p, $ctx), 'applied' => $applied];
        });
    }

    /**
     * POST /api/v1/ai/proposals/{proposal}/reject {note?}
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function reject(User $user, PlanProposal $proposal, array $body): array
    {
        $data = AiError::validate($body, ['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $ctx = Context::for($user);

        return DB::transaction(function () use ($proposal, $data, $ctx): array {
            /** @var PlanProposal $p */
            $p = PlanProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            if ($p->status !== ProposalStatus::Pending) {
                throw AiError::conflict('not_pending', 'This proposal was '.$p->status->value.' already.', ['status' => $p->status->value]);
            }
            $p->status = ProposalStatus::Rejected;
            $p->decided_at = now();
            $note = trim((string) ($data['note'] ?? ''));
            $p->decision_note = $note === '' ? null : $note;
            $p->save();

            return ['proposal' => self::view($p, $ctx)];
        });
    }

    /**
     * What stands between this proposal and the plan as it is now: one row per change that no
     * longer applies, {index, op, problem: gone|changed|day_is_over|no_week, fields?}. A plan
     * draft has one: its first week is over.
     *
     * @return list<array<string, mixed>>
     */
    public static function problems(PlanProposal $p, Context $ctx, bool $lock = false): array
    {
        $payload = is_array($p->payload) ? $p->payload : [];
        if (PlanDraft::in($p)) {
            return PlanDraft::isPast($ctx, $payload['draft']) ? [['index' => null, 'op' => null, 'problem' => 'day_is_over']] : [];
        }
        $training = $p->kind->value === 'training_plan';
        $out = [];
        foreach (array_values((array) ($payload['changes'] ?? [])) as $i => $c) {
            $op = (string) ($c['op'] ?? '');
            $before = is_array($c['before'] ?? null) ? $c['before'] : null;
            $after = is_array($c['after'] ?? null) ? $c['after'] : [];
            if ($op !== 'add') {
                $id = $training ? ($c['session_id'] ?? null) : ($c['entry_id'] ?? null);
                $q = $training
                    ? PlanSession::query()->where('training_plan_id', $p->training_plan_id)
                    : MealPlanEntry::query();
                if ($lock) {
                    $q->lockForUpdate();
                }
                $row = $id === null ? null : $q->find((int) $id);
                if ($row === null) {
                    $out[] = ['index' => $i, 'op' => $op, 'problem' => 'gone'];

                    continue;
                }
                $now = $training ? self::sessionValues($row) : self::entryValues($row);
                $differ = [];
                foreach ($before ?? [] as $field => $value) {
                    if (array_key_exists($field, $now) && ! self::same($value, $now[$field])) {
                        $differ[] = $field;
                    }
                }
                if ($differ !== []) {
                    $out[] = ['index' => $i, 'op' => $op, 'problem' => 'changed', 'fields' => $differ];

                    continue;
                }
                if ($now['date'] < $ctx->today) {
                    $out[] = ['index' => $i, 'op' => $op, 'problem' => 'day_is_over'];

                    continue;
                }
            }
            if (isset($after['date']) && is_string($after['date']) && $after['date'] < $ctx->today) {
                $out[] = ['index' => $i, 'op' => $op, 'problem' => 'day_is_over'];

                continue;
            }
            if ($training && isset($after['date']) && self::weekOf($p, (string) $after['date']) === null) {
                $out[] = ['index' => $i, 'op' => $op, 'problem' => 'no_week'];
            }
        }
        if ($training && TrainingPlan::query()->whereKey($p->training_plan_id)->doesntExist()) {
            $out[] = ['index' => null, 'op' => null, 'problem' => 'gone'];
        }

        return $out;
    }

    /**
     * A whole plan, through the writer a pasted plan file goes through (PlanImport).
     *
     * @return array<string, mixed>
     */
    private static function applyDraft(PlanProposal $p, Context $ctx): array
    {
        $payload = $p->payload;
        $answer = PlanImport::run($ctx->user, PlanDraft::text($ctx, $payload['draft'], $payload['why'] ?? null, $payload['gives_up'] ?? null), false);
        if ($answer['refused'] !== null) {
            throw AiError::conflict('plan_refused', 'The draft cannot be saved as a plan; nothing was applied. Ask the coach for a new one.', ['refused' => $answer['refused']]);
        }
        $p->training_plan_id = (int) $answer['plan']['id'];

        return ['weeks' => (int) $answer['plan']['weeks'], 'sessions' => (int) $answer['plan']['sessions']];
    }

    /**
     * A training plan proposal, through the plan's own writer (App\Domain\Plans\Writes\PlanWrites):
     * the same rules as a hand edit on the plan screen (a day that is over is never rewritten, a
     * move lands inside a week of the plan, "moved" is measured from the date first planned).
     *
     * @return array<string, mixed>
     */
    private static function applyTraining(PlanProposal $p, Context $ctx): array
    {
        $counts = ['moved' => 0, 'changed' => 0, 'added' => 0, 'removed' => 0, 'skipped' => 0];
        $plan = TrainingPlan::query()->findOrFail($p->training_plan_id);
        foreach (array_values((array) ($p->payload['changes'] ?? [])) as $c) {
            $after = is_array($c['after'] ?? null) ? $c['after'] : [];
            $op = (string) $c['op'];
            if ($op === 'add') {
                TrainingPlanWrites::add($ctx, $plan, TrainingPlanWrites::validated(self::sessionFields($after)), (string) Str::uuid());
                $counts['added']++;

                continue;
            }
            /** @var PlanSession $session */
            $session = PlanSession::query()->where('training_plan_id', $p->training_plan_id)->findOrFail((int) $c['session_id']);
            if ($op === 'remove') {
                TrainingPlanWrites::remove($ctx, $session);
                $counts['removed']++;

                continue;
            }
            if ($op === 'skip') {
                TrainingPlanWrites::apply($ctx, $session, TrainingPlanWrites::validated(['skip_reason' => $after['skip_reason'] ?? 'other']));
                $counts['skipped']++;

                continue;
            }
            TrainingPlanWrites::apply($ctx, $session, TrainingPlanWrites::validated(self::sessionFields($after)));
            $counts[$op === 'move' ? 'moved' : 'changed']++;
        }

        return $counts;
    }

    /**
     * The fields of a proposal's `after` that the plan's writer takes.
     *
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    private static function sessionFields(array $after): array
    {
        return array_intersect_key($after, array_flip(['date', 'sport_type', 'dose', 'load_planned', 'title', 'prescription_md', 'is_key', 'skip_reason']));
    }

    /** @return array<string, mixed> */
    private static function applyMealPlan(PlanProposal $p, Context $ctx): array
    {
        $counts = ['added' => 0, 'changed' => 0, 'removed' => 0, 'skipped' => 0];
        foreach (array_values((array) ($p->payload['changes'] ?? [])) as $c) {
            $after = is_array($c['after'] ?? null) ? $c['after'] : [];
            $op = (string) $c['op'];
            if ($op === 'add') {
                PlanWrites::addEntry($ctx, self::entryBody($after) + ['client_id' => (string) Str::uuid()]);
                $counts['added']++;

                continue;
            }
            /** @var MealPlanEntry $entry */
            $entry = MealPlanEntry::query()->findOrFail((int) $c['entry_id']);
            if ($op === 'remove') {
                PlanWrites::deleteEntry($ctx, $entry);
                $counts['removed']++;

                continue;
            }
            if ($op === 'skip') {
                PlanWrites::updateEntry($ctx, $entry, ['skipped' => true]);
                $counts['skipped']++;

                continue;
            }
            // change: servings, title and time edit the entry; a new day, slot or dish replaces it
            // (an entry's key stays put once written, and a logged meal pointing at it keeps it)
            $moves = array_intersect_key($after, array_flip(['date', 'slot', 'recipe_id', 'sentence']));
            $moves = array_filter($moves, fn ($v, $k) => ! self::same($v, self::entryValues($entry)[$k] ?? null), ARRAY_FILTER_USE_BOTH);
            if ($moves === []) {
                PlanWrites::updateEntry($ctx, $entry, array_intersect_key($after, array_flip(['servings', 'title', 'time'])));
            } else {
                if ($entry->meals()->exists()) {
                    throw AiError::conflict('entry_in_use', 'A logged meal points at this planned meal, so it cannot move or become another dish; nothing was applied.');
                }
                $now = self::entryValues($entry);
                $merged = [
                    'date' => $after['date'] ?? $now['date'],
                    'slot' => $after['slot'] ?? $now['slot'],
                    'servings' => $after['servings'] ?? $now['servings'],
                    'time' => array_key_exists('time', $after) ? $after['time'] : $now['time'],
                    'title' => $after['title'] ?? (isset($after['recipe_id']) || isset($after['sentence']) ? null : $now['title']),
                ];
                if (isset($after['recipe_id']) || isset($after['sentence'])) {
                    $merged['recipe_id'] = $after['recipe_id'] ?? null;
                    $merged['sentence'] = $after['sentence'] ?? null;
                } else {
                    $merged['recipe_id'] = $now['recipe_id'];
                    // an entry written as a title only (a plan file's dish) moves as that dish in words
                    $merged['sentence'] = $now['sentence'] ?? ($now['recipe_id'] === null ? $now['title'] : null);
                }
                PlanWrites::deleteEntry($ctx, $entry);
                PlanWrites::addEntry($ctx, self::entryBody($merged) + ['client_id' => (string) Str::uuid()]);
            }
            $counts['changed']++;
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    private static function entryBody(array $v): array
    {
        return array_filter([
            'date' => $v['date'] ?? null,
            'slot' => $v['slot'] ?? null,
            'recipe_id' => $v['recipe_id'] ?? null,
            'sentence' => $v['sentence'] ?? null,
            'title' => $v['title'] ?? null,
            'servings' => $v['servings'] ?? null,
            'time' => $v['time'] ?? null,
        ], fn ($x) => $x !== null);
    }

    /** The week of the proposal's plan that holds a day. */
    private static function weekOf(PlanProposal $p, string $date): ?PlanWeek
    {
        /** @var PlanWeek|null */
        return PlanWeek::query()->where('training_plan_id', $p->training_plan_id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
    }

    /**
     * A session as the proposal tool reads it (ProposePlanChangeTool "before").
     *
     * @return array<string, mixed>
     */
    public static function sessionValues(PlanSession $s): array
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

    /**
     * A meal plan entry as the proposal tool reads it (ProposeMealPlanChangeTool "before").
     *
     * @return array<string, mixed>
     */
    public static function entryValues(MealPlanEntry $e): array
    {
        return [
            'entry_key' => $e->entry_key,
            'date' => $e->local_date->format('Y-m-d'),
            'slot' => $e->slot?->value ?? $e->slot,
            'title' => $e->title,
            'recipe_id' => $e->recipe_id === null ? null : (int) $e->recipe_id,
            'sentence' => $e->sentence,
            'servings' => $e->servings,
            'time' => $e->time === null ? null : substr((string) $e->time, 0, 5),
            'kcal' => $e->kcal,
            'skipped' => $e->skipped_at !== null,
        ];
    }

    /** Equal as JSON would carry them: numbers by value (90 == 90.0), the rest strictly. */
    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return abs((float) $a - (float) $b) < 1e-9;
        }
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }

        return $a === $b;
    }
}
