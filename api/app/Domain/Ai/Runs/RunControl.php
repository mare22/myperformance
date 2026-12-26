<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Domain\Ai\Agent\AgentClient;
use App\Domain\Ai\Processing;
use App\Domain\Ai\RunTokens;
use App\Jobs\Ai\CancelAgentRunJob;
use App\Models\AiJob;
use App\Models\Enums\AiJobStatus;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Stopping runs: the user's cancel (DELETE /api/v1/ai/runs/{id}) and mp:ai-sweep, which ends
 * what the worker lost - a run past its timeout, a cancel nobody answered, a run that never
 * started.
 *
 * A cancel revokes the run's MCP token at once (nothing more is read or written from that
 * moment), ends a queued run here, and asks mp-agent to stop a running one; the worker's result
 * (cancelled, with what it cost) then ends it, or the sweep does after ai.runs.cancel_grace_s.
 */
final class RunControl
{
    public function __construct(private readonly AgentClient $agent) {}

    /** The signed-in user's cancel. Returns the run as it is now. */
    public static function cancel(AiJob $job): AiJob
    {
        if (! $job->isActive()) {
            return $job;
        }
        if ($job->status === AiJobStatus::Queued) {
            RunFinisher::cancel($job);

            return $job->refresh();
        }
        RunTokens::revoke($job);
        $marked = AiJob::query()->whereKey($job->getKey())->where('status', AiJobStatus::Running->value)
            ->whereNull('cancel_requested_at')->update(['cancel_requested_at' => now()]);
        if ($marked === 1) {
            CancelAgentRunJob::dispatch((int) $job->getKey());
        }

        return $job->refresh();
    }

    /** CancelAgentRunJob: DELETE /runs/{id} at the worker. */
    public function tellAgentToStop(int $runId): void
    {
        $userId = AiJob::acrossUsers()->whereKey($runId)->value('user_id');
        $email = $userId === null ? null : User::query()->whereKey($userId)->value('email');
        $email = is_string($email) ? $email : null;
        $answer = $this->agent->cancel($runId, AgentClient::urlFor($email), AgentClient::keyFileFor($email));
        if ($answer['status'] === 202) {
            return;
        }
        if ($userId === null) {
            return;
        }
        // 404: the worker does not have it (finished, or lost in a restart); unreachable: it
        // cannot be told, and the token is revoked already. Either way the run ends here.
        if ($answer['status'] === 404 || $answer['status'] === 0) {
            UserScope::actingAs((int) $userId, function () use ($runId): void {
                $job = AiJob::query()->find($runId);
                if ($job !== null && $job->isActive()) {
                    $job->cancel_requested_at !== null ? RunFinisher::cancel($job) : RunFinisher::fail($job, 'timeout');
                }
            });

            return;
        }
        Log::warning('AI run cancel refused by mp-agent', ['run' => $runId, 'status' => $answer['status'], 'code' => $answer['code']]);
    }

    /**
     * mp:ai-sweep (every minute). Returns what it did, by kind.
     *
     * @return array<string, int>
     */
    public static function sweep(): array
    {
        $done = ['timed_out' => 0, 'cancelled' => 0, 'not_started' => 0, 'processing_resumed' => 0];
        $grace = (int) config('ai.runs.grace_s', 90);
        $cancelGrace = (int) config('ai.runs.cancel_grace_s', 30);
        $queuedMax = (int) config('ai.runs.queued_max_s', 900);

        /** @var iterable<AiJob> $running */
        $running = AiJob::acrossUsers()->where('status', AiJobStatus::Running->value)->orderBy('id')->limit(500)->get();
        foreach ($running as $job) {
            UserScope::actingAs((int) $job->user_id, function () use ($job, $grace, $cancelGrace, &$done): void {
                $timeout = (int) (config('ai.runs.'.RunViews::kindOf($job).'.timeout_s') ?? 300);
                $started = $job->started_at;
                if ($job->cancel_requested_at !== null && $job->cancel_requested_at->lt(now()->subSeconds($cancelGrace))) {
                    RunFinisher::cancel($job);
                    $done['cancelled']++;
                } elseif ($job->dispatched_at === null && $started !== null && $started->lt(now()->subSeconds(120))) {
                    // claimed but never handed over (the starting worker died in between)
                    RunFinisher::fail($job, 'not_started');
                    $done['not_started']++;
                } elseif ($started === null || $started->lt(now()->subSeconds($timeout + $grace))) {
                    RunFinisher::fail($job, 'timeout');
                    CancelAgentRunJob::dispatch((int) $job->getKey());
                    $done['timed_out']++;
                }
            });
        }

        // queued chat and test runs nobody started (a processing run waits its turn: next() below)
        /** @var iterable<AiJob> $stale */
        $stale = AiJob::acrossUsers()->where('status', AiJobStatus::Queued->value)
            ->where(fn ($q) => $q->whereNotIn('kind', Processing::KINDS)->orWhere('created_at', '<', now()->subHours(2)))
            ->where('created_at', '<', now()->subSeconds($queuedMax))->orderBy('id')->limit(500)->get();
        foreach ($stale as $job) {
            UserScope::actingAs((int) $job->user_id, function () use ($job, &$done): void {
                RunFinisher::fail($job, 'not_started');
                $done['not_started']++;
            });
        }

        // a user with processing runs waiting and none running: start the next (a lost hand-over)
        $waiting = AiJob::acrossUsers()->whereIn('kind', Processing::KINDS)->where('status', AiJobStatus::Queued->value)
            ->distinct()->pluck('user_id');
        foreach ($waiting as $userId) {
            Processing::next((int) $userId);
            $done['processing_resumed']++;
        }

        return $done;
    }
}
