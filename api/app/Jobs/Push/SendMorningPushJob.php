<?php

namespace App\Jobs\Push;

use App\Domain\Push\Morning;
use App\Domain\Push\PushError;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * One user's morning notification (App\Domain\Push\Morning). Morning::send claims the local day
 * before it sends, so a job that runs twice sends once; one try: a morning reminder retried an
 * hour later is worse than none.
 */
class SendMorningPushJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public readonly int $userId) {}

    public function handle(): void
    {
        $user = User::query()->find($this->userId);
        if ($user === null || ! Morning::due($user)) {
            return;
        }
        try {
            $result = Morning::send($user);
        } catch (PushError $e) {
            $result = ['sent' => 0, 'skipped' => $e->errorCode];
        }
        Log::info('Morning push', ['user_id' => $this->userId] + array_intersect_key($result, array_flip(['date', 'sent', 'skipped', 'devices', 'removed', 'failed', 'inbox'])));
    }
}
