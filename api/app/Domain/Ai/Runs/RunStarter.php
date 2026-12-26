<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Domain\Ai\Access;
use App\Domain\Ai\Agent\AgentClient;
use App\Domain\Ai\Agent\RunCallbackKey;
use App\Domain\Ai\Processing;
use App\Domain\Ai\RunTokens;
use App\Domain\Ai\Settings;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Enums\AiJobStatus;
use App\Models\Meal;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hands one queued run to mp-agent (App\Jobs\Ai\StartAgentRunJob):
 *
 * 1. claim it: queued -> running in one guarded UPDATE, so two workers (a retried queue job, a
 *    sweep) never start it twice; a processing run is claimed only while no other one of the
 *    user runs (an advisory lock per user makes "check, then claim" one step);
 * 2. check again what may have changed while it waited (credential, budget, the meal or session
 *    still waiting to be processed, the account);
 * 3. mint the run's MCP token (RunTokens, 15 min, the run's scope and target) and POST the run,
 *    signed. The credential and the token exist in this request body and mp-agent's one child
 *    process only - never logged, queued or stored.
 *
 * A worker that is busy (429) puts the run back in the queue (the token is revoked; the next try
 * mints a new one). A lost answer is retried with the same run id: mp-agent answers 409
 * run_exists to a run it already has, so a run is never started twice, and the writes are
 * guarded on their own (a costed meal is never costed again).
 */
final class RunStarter
{
    public const STARTED = 'started';

    public const BUSY = 'busy';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public function __construct(private readonly AgentClient $agent) {}

    public function start(int $jobId): string
    {
        $userId = AiJob::acrossUsers()->whereKey($jobId)->value('user_id');
        if ($userId === null) {
            return self::SKIPPED;
        }

        return UserScope::actingAs((int) $userId, fn () => $this->startAs((int) $userId, $jobId));
    }

    private function startAs(int $userId, int $jobId): string
    {
        /** @var AiJob|null $job */
        $job = AiJob::query()->find($jobId);
        if ($job === null || $job->status !== AiJobStatus::Queued) {
            return self::SKIPPED;
        }
        $user = User::query()->find($userId);
        if ($user === null) {
            return self::SKIPPED; // the account is gone, and its rows (this job too) with it
        }
        $settings = Settings::of($user);
        $credential = Settings::credential($settings);
        if ($credential === null) {
            RunFinisher::fail($job, 'ai_not_configured');

            return self::FAILED;
        }
        $remaining = Access::remainingBudget($user, $settings);
        if ($remaining !== null && $remaining <= 0.0) {
            RunFinisher::fail($job, 'budget_exceeded');

            return self::FAILED;
        }
        $scope = RunPrompts::scopeOf($job);
        $target = null;
        if ($scope !== AiRunToken::SCOPE_CHAT) {
            $target = $job->subject;
            $why = Processing::notProcessable($target);
            if ($why !== null) {
                RunFinisher::fail($job, $why);

                return self::FAILED;
            }
        }

        if (! $this->claim($job, $scope, $settings->provider?->value, (string) $settings->model, (string) $settings->effort)) {
            return self::SKIPPED;
        }
        $job->refresh();

        // an API key with a budget: this run's share of what is left (never what another running
        // run already holds), sent as its cap
        $reservation = Access::reserve($user, $settings, $job);
        if (($reservation['wait'] ?? false) === true) {
            AiJob::query()->whereKey($job->getKey())->where('status', AiJobStatus::Running->value)
                ->update(['status' => AiJobStatus::Queued->value, 'started_at' => null]);

            return self::BUSY;
        }
        if (($reservation['spent'] ?? false) === true) {
            RunFinisher::fail($job, 'budget_exceeded');

            return self::FAILED;
        }
        $cap = $reservation['cap'] ?? null;

        $limits = (array) config('ai.runs.'.(($job->input['purpose'] ?? null) === 'test' ? 'test' : $scope), []);
        $token = RunTokens::mint($job, $scope, $target instanceof Meal || $target instanceof StrengthSession ? $target : null,
            min(RunTokens::TTL_MAX, (int) ($limits['timeout_s'] ?? 300) + 120));
        $body = [
            'run_id' => (string) $job->getKey(),
            'user_id' => $userId,
            'kind' => $scope,
            'model' => (string) $job->model,
            'effort' => (string) $job->effort,
            'credential' => $credential,
            'mcp' => ['url' => (string) config('ai.mcp.url'), 'token' => $token],
            // the key this run's events must be signed with (the events route accepts no other)
            'callback_key' => RunCallbackKey::for((int) $job->getKey()),
            'system_prompt' => RunPrompts::system($scope, $user),
            'prompt' => match (true) {
                ($job->input['purpose'] ?? null) === 'test' => RunPrompts::test(),
                $scope === AiRunToken::SCOPE_MEAL_PARSE => RunPrompts::processMeal($job),
                $scope === AiRunToken::SCOPE_STRENGTH_PARSE => RunPrompts::processStrength($job),
                default => RunPrompts::chat($job),
            },
            'max_turns' => (int) ($limits['max_turns'] ?? 10),
            'timeout_s' => (int) ($limits['timeout_s'] ?? 180),
        ];
        if ($cap !== null) {
            $body['max_budget_usd'] = $cap;
        }
        unset($credential, $token);

        $answer = ['status' => 0, 'code' => 'unreachable', 'body' => []];
        $worker = AgentClient::urlFor($user->email);
        $keyFile = AgentClient::keyFileFor($user->email);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $answer = $this->agent->start($body, $worker, $keyFile);
            if ($answer['status'] !== 0 && $answer['status'] < 500) {
                break;
            }
            // a run whose result arrived meanwhile (the first POST did reach the worker) is done
            if ($job->refresh()->status !== AiJobStatus::Running) {
                unset($body);

                return self::STARTED;
            }
            usleep(200_000 * $attempt);
        }
        unset($body);

        $status = $answer['status'];
        if ($status === 202 || ($status === 409 && $answer['code'] === 'run_exists')) {
            AiJob::query()->whereKey($job->getKey())->whereNull('dispatched_at')->update(['dispatched_at' => now()]);

            return self::STARTED;
        }
        if ($status === 429 || $status === 503) {
            // the worker is full (or restarting): back in the queue, the token gone with this try
            RunTokens::revoke($job);
            AiJob::query()->whereKey($job->getKey())->where('status', AiJobStatus::Running->value)
                ->update(['status' => AiJobStatus::Queued->value, 'started_at' => null]);

            return self::BUSY;
        }
        Log::warning('AI run refused by mp-agent', ['run' => $job->getKey(), 'user' => $userId, 'status' => $status, 'code' => $answer['code'], 'field' => $answer['body']['field'] ?? null]);
        RunFinisher::fail($job->refresh(), $status === 0 ? 'agent_unreachable' : 'agent_refused');

        return self::FAILED;
    }

    /**
     * queued -> running, once. A processing run waits while another one of the user is
     * running (one at a time per user; Processing::next starts the next when one ends).
     */
    private function claim(AiJob $job, string $scope, ?string $provider, string $model, string $effort): bool
    {
        return DB::transaction(function () use ($job, $scope, $provider, $model, $effort): bool {
            if ($scope !== AiRunToken::SCOPE_CHAT) {
                DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [Processing::LOCK_CLASS, (int) $job->user_id]);
                $busy = AiJob::query()->whereIn('kind', Processing::KINDS)->where('status', AiJobStatus::Running->value)
                    ->whereKeyNot($job->getKey())->exists();
                if ($busy) {
                    return false;
                }
            }

            return AiJob::query()->whereKey($job->getKey())->where('status', AiJobStatus::Queued->value)->update([
                'status' => AiJobStatus::Running->value,
                'started_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'provider' => $provider,
                'model' => $model,
                'effort' => $effort,
            ]) === 1;
        });
    }
}
