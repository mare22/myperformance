<?php

namespace App\Jobs\Ai;

use App\Domain\Ai\Runs\RunControl;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tell mp-agent to stop a run (DELETE /runs/{id}, signed). Queued because only mp-queue reaches
 * the worker (network mp-agent-ctl). The run ends when the worker's result arrives (cancelled,
 * with its usage), or here when the worker no longer has it.
 */
class CancelAgentRunJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 3;

    public function __construct(public readonly int $runId) {}

    public function backoff(): array
    {
        return [2, 5];
    }

    public function handle(RunControl $control): void
    {
        $control->tellAgentToStop($this->runId);
    }
}
