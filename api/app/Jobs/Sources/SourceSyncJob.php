<?php

namespace App\Jobs\Sources;

use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSync;
use App\Models\Enums\SourceProvider;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * One sync run of a user's activity source (App\Domain\Sources\SourceSync) on the long queue.
 * Strava keeps its own StravaSyncJob (the jobs already queued name it); Garmin's runs come
 * through here: from the connect, "Sinhronizuj" and mp:garmin-sync.
 *
 * Unique per user and provider until it starts; the run's own lock keeps two runs apart.
 * Refusals (not enabled, not connected) end it quietly: the status screen says why.
 */
class SourceSyncJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public readonly int $userId, public readonly string $provider, public readonly string $mode = 'scheduled')
    {
        // the long queue in production; a test (QUEUE_CONNECTION=sync) never reaches Redis
        if (config('queue.default') !== 'sync') {
            $this->onConnection('redis-long')->onQueue('long');
        }
    }

    public function uniqueId(): string
    {
        return 'source-sync:'.$this->provider.':'.$this->userId;
    }

    public function handle(SourceSync $sync): void
    {
        $user = User::query()->find($this->userId);
        $provider = SourceProvider::tryFrom($this->provider);
        if ($user === null || $provider === null) {
            return;
        }
        try {
            $sync->run($user, $provider, $this->mode);
        } catch (SourceError $e) {
            Log::info('Source sync not run', ['user_id' => $this->userId, 'provider' => $this->provider, 'code' => $e->errorCode]);
        }
    }
}
