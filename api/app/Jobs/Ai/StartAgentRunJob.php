<?php

namespace App\Jobs\Ai;

use App\Domain\Ai\Runs\RunFinisher;
use App\Domain\Ai\Runs\RunStarter;
use App\Models\AiJob;
use App\Models\Scopes\UserScope;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hand one queued AI run to mp-agent (App\Domain\Ai\Runs\RunStarter).
 * The payload is the run's id and nothing else: the credential, the MCP token and the prompt are
 * built inside handle() and never reach the queue (Horizon keeps payloads in Redis).
 *
 * Retries never start a run twice: RunStarter claims queued -> running once, and a run that is
 * no longer queued is skipped. A busy worker (429) puts the run back and this job tries again in
 * a few seconds, for up to ten minutes.
 */
class StartAgentRunJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 60;

    public int $maxExceptions = 2;

    public function __construct(public readonly int $runId) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(RunStarter $starter): void
    {
        if ($starter->start($this->runId) === RunStarter::BUSY) {
            $this->release(5);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('AI run could not be started', ['run' => $this->runId, 'error' => $e === null ? null : $e::class]);
        $userId = AiJob::acrossUsers()->whereKey($this->runId)->value('user_id');
        if ($userId !== null) {
            UserScope::actingAs((int) $userId, function (): void {
                $job = AiJob::query()->find($this->runId);
                if ($job !== null) {
                    RunFinisher::fail($job, 'not_started');
                }
            });
        }
    }
}
