<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\ChatRole;
use App\Models\Meal;
use App\Models\StrengthSession;

/**
 * A run as the API shows it. Never the credential, the MCP token, the
 * prompt or the worker's session id: what a screen needs to follow a run and say how it ended.
 */
final class RunViews
{
    /** Why a run ended badly, by code; the screens translate the code (en here for logs and agents). */
    public const ERRORS = [
        'auth_failed' => 'The AI credential was refused. Check it in Settings -> AI.',
        'rate_limited' => 'The AI provider is limiting requests right now. Try again in a little while.',
        'budget' => 'The AI budget for this credential is used up.',
        'timeout' => 'The answer took too long and was stopped.',
        'refused' => 'The model declined to answer this.',
        'max_turns' => 'The run used every step it was allowed without finishing.',
        'internal' => 'Something went wrong while running the AI.',
        'confinement' => 'Your organisation\'s Claude Code settings add hooks, tools or servers this app never runs.',
        'agent_unreachable' => 'The AI worker could not be reached.',
        'agent_refused' => 'The AI worker refused the run.',
        'not_started' => 'The run was never started.',
        'ai_not_configured' => 'The AI is off for this account.',
        'budget_exceeded' => 'This month\'s budget for the API key is spent.',
        'subject_gone' => 'The item was deleted before it was processed.',
        'already_costed' => 'The meal was costed before the run started.',
        'already_parsed' => 'The session was parsed before the run started.',
        'not_manual' => 'A session logged set by set has no sentence to parse.',
        'no_sentence' => 'The session has no sentence to parse.',
        'not_written' => 'The run ended without writing anything back.',
    ];

    public static function kindOf(AiJob $job): string
    {
        if (($job->input['purpose'] ?? null) === 'test') {
            return 'test';
        }

        return RunPrompts::scopeOf($job);
    }

    /** @return array{kind: string, message: string}|null */
    public static function error(AiJob $job): ?array
    {
        if ($job->error_kind === null) {
            return null;
        }

        return ['kind' => (string) $job->error_kind, 'message' => self::ERRORS[$job->error_kind] ?? self::ERRORS['internal']];
    }

    /** @return array<string, mixed> */
    public static function run(AiJob $job, ?int $messageId = null): array
    {
        $subject = null;
        if ($job->subject_id !== null) {
            $subject = [
                'type' => $job->subject_type === (new Meal)->getMorphClass() ? 'meal'
                    : ($job->subject_type === (new StrengthSession)->getMorphClass() ? 'strength_session' : 'other'),
                'id' => (int) $job->subject_id,
            ];
        }
        $result = is_array($job->result) ? $job->result : [];
        $finished = ! $job->isActive();
        if ($messageId === null && $job->chat_thread_id !== null) {
            $messageId = ChatMessage::query()->where('ai_job_id', $job->getKey())->where('role', ChatRole::Assistant->value)->value('id');
        }
        $input = is_array($job->input) ? $job->input : [];

        return [
            'id' => (int) $job->getKey(),
            'kind' => self::kindOf($job),
            'status' => $job->status->value,
            'active' => ! $finished,
            'cancel_requested' => $job->cancel_requested_at !== null,
            'error' => self::error($job),
            'thread_id' => $job->chat_thread_id === null ? null : (int) $job->chat_thread_id,
            'message_id' => $messageId === null ? null : (int) $messageId,
            'subject' => $subject,
            'processing' => isset($result['outcome']) ? [
                'outcome' => $result['outcome'],
                'question' => $result['question'] ?? null,
                'reason' => $result['reason'] ?? null,
            ] : null,
            'answered' => isset($input['answer']) ? ['question' => $input['question'] ?? null, 'answer' => $input['answer']] : null,
            'reply' => self::kindOf($job) === 'test' ? ($result['reply'] ?? null) : null,
            'queue_position' => self::queuePosition($job),
            'provider' => $job->provider?->value,
            'model' => $job->model,
            'effort' => $job->effort,
            'usage' => $finished && ($job->cost_usd !== null || $job->input_tokens !== null) ? [
                'input_tokens' => $job->input_tokens,
                'output_tokens' => $job->output_tokens,
                'cache_read_tokens' => $job->cache_read_tokens,
                'cache_write_tokens' => $job->cache_write_tokens,
                'cost_usd' => $job->cost_usd === null ? null : (float) $job->cost_usd,
                // a call was cut off (a Stop, a timeout) or the result never came: tokens are floors,
                // and the cost is the CLI's price of what finished plus an estimate (or the run's
                // budget reservation): `cost_basis` cli | estimated | reserved
                'partial' => (bool) ($result['usage_partial'] ?? false),
                'cost_basis' => $result['cost_basis'] ?? ($job->cost_usd === null ? null : 'cli'),
            ] : null,
            'created_at' => $job->created_at?->toIso8601String(),
            'started_at' => $job->started_at?->toIso8601String(),
            'finished_at' => $job->finished_at?->toIso8601String(),
            'stream_url' => '/api/v1/ai/runs/'.$job->getKey().'/stream',
        ];
    }

    /** 1 = next to start (or running); null for a run that is not a waiting processing run. */
    private static function queuePosition(AiJob $job): ?int
    {
        if ($job->status !== AiJobStatus::Queued || $job->subject_id === null) {
            return null;
        }

        return 1 + AiJob::query()->whereIn('kind', ['meal_parse', 'strength_parse'])
            ->where(fn ($q) => $q->where('status', AiJobStatus::Running->value)
                ->orWhere(fn ($w) => $w->where('status', AiJobStatus::Queued->value)->where('id', '<', $job->getKey())))
            ->count();
    }
}
