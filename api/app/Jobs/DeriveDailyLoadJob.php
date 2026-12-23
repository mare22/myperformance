<?php

namespace App\Jobs;

use App\Domain\Training\Derive\DailyLoads;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuild one user's daily_loads (load, CTL, ATL, TSB, ACWR, ramp, monotony, strain) from the
 * activity metrics. Runs after a derive batch, and on its own when only the date moved on.
 *
 * Unique per user until it starts: a second request while one waits is the same work and is
 * dropped, but one made while it runs is queued, because it may have newer metrics to read.
 */
class DeriveDailyLoadJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    /** Seconds the uniqueness lock lives if the job never starts. */
    public int $uniqueFor = 600;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(DailyLoads $dailyLoads): void
    {
        $dailyLoads->rebuild($this->userId);
    }
}
