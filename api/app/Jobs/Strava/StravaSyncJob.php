<?php

namespace App\Jobs\Strava;

use App\Domain\Strava\StravaError;
use App\Domain\Strava\StravaSync;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * One Strava sync run for one user (App\Domain\Strava\StravaSync), on the long queue: a run may
 * fetch dozens of activities and their streams. Queued by the connect, by a webhook event, by
 * "Sinhronizuj" and every 15 minutes by mp:strava-sync while a backfill is pending.
 *
 * Unique per user until it starts (a burst of webhook events is one run); StravaSync's own lock
 * keeps two runs of one user apart. Refusals (not connected, not configured) end
 * it quietly: the status screen says why.
 */
class StravaSyncJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public readonly int $userId, public readonly string $mode = 'scheduled')
    {
        // the long queue in production; a test (QUEUE_CONNECTION=sync) never reaches Redis
        if (config('queue.default') !== 'sync') {
            $this->onConnection('redis-long')->onQueue('long');
        }
    }

    public function uniqueId(): string
    {
        return 'strava-sync:'.$this->userId;
    }

    public function handle(StravaSync $sync): void
    {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }
        try {
            $sync->run($user, $this->mode);
        } catch (StravaError $e) {
            Log::info('Strava sync not run', ['user_id' => $this->userId, 'code' => $e->errorCode]);
        }
    }
}
