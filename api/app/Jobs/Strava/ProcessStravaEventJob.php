<?php

namespace App\Jobs\Strava;

use App\Domain\Strava\RateLimited;
use App\Domain\Strava\StravaError;
use App\Domain\Strava\Webhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One stored Strava webhook event (App\Domain\Strava\Webhook::process). Idempotent: an event
 * already processed is not handled again. A spent budget puts it back until the window resets;
 * any other refusal is written on the event as its outcome.
 */
class ProcessStravaEventJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 5;

    public function __construct(public readonly int $eventId) {}

    public function handle(Webhook $webhook): void
    {
        try {
            $webhook->process($this->eventId);
        } catch (RateLimited $e) {
            $this->release(max(60, $e->resumesAt->getTimestamp() - time()));
        } catch (StravaError $e) {
            DB::table('strava_webhook_events')->where('id', $this->eventId)->whereNull('processed_at')
                ->update(['processed_at' => now(), 'outcome' => mb_substr($e->errorCode, 0, 32)]);
            Log::info('Strava event not applied', ['event_id' => $this->eventId, 'code' => $e->errorCode]);
        }
    }
}
