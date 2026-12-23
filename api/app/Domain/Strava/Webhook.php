<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Training\Derive\DeriveQueue;
use App\Jobs\Strava\ProcessStravaEventJob;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Activity;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Strava's push subscription.
 *
 * - verify(): Strava's GET with hub.mode=subscribe, hub.verify_token and hub.challenge (PHP turns
 *   the dots into underscores); the challenge is echoed only when the token is ours.
 * - receive(): a POST event is checked for shape and for our subscription id (nothing is stored
 *   until STRAVA_WEBHOOK_SUBSCRIPTION_ID is set), stored once (the whole event is the unique key,
 *   so a retry or a duplicate is one row) and handed to the queue; Strava gets 200 at once (it
 *   wants an answer within two seconds). At most PENDING_CAP events of one athlete wait at a time.
 * - process(): never trusts the body. Create and update queue a sync of that athlete's user (an
 *   update also makes the activity's detail be fetched again); a delete is confirmed by asking
 *   Strava for the activity (404) before it is soft-deleted; a deauthorization
 *   (athlete, updates.authorized = "false") is confirmed by Strava refusing the token before the
 *   tokens are forgotten. A forged event costs at most one request and changes nothing.
 *
 * The endpoint is public and unsigned (that is how Strava works) and anyone who knows a connected
 * athlete's public id can make up events with new event times, so what an event may spend of the
 * one Strava budget every user shares is bounded per user: one webhook sync per SYNC_DEBOUNCE
 * seconds (a create in between waits for the scheduled sync, every 15 minutes), one deauthorization
 * check per account per SYNC_DEBOUNCE, CONFIRMS_PER_HOUR delete confirmations and
 * REFETCHES_PER_DAY detail refetches (each activity at most once an hour). Past a bound the event
 * is recorded with its outcome and nothing is spent; the scheduled sync's listing still catches
 * new and deleted activities in its window.
 */
final class Webhook
{
    /** events of one athlete waiting to be processed, at most */
    public const PENDING_CAP = 50;

    /** one webhook sync (and one deauthorization check) per user in this many seconds */
    public const SYNC_DEBOUNCE = 300;

    /** delete confirmations (one request each) per user and hour */
    public const CONFIRMS_PER_HOUR = 20;

    /** activities whose detail an update makes be fetched again, per user and day */
    public const REFETCHES_PER_DAY = 50;

    public function __construct(private readonly TokenManager $tokens, private readonly Connection $connection) {}

    /** @return string|null the challenge to echo, or null to refuse */
    public static function verify(Request $request): ?string
    {
        $token = StravaConfig::verifyToken();
        $mode = self::hub($request, 'mode');
        $given = self::hub($request, 'verify_token');
        $challenge = self::hub($request, 'challenge');
        if ($token === null || $mode !== 'subscribe' || $given === null || $challenge === null
            || ! hash_equals($token, $given) || strlen($challenge) > 255) {
            return null;
        }

        return $challenge;
    }

    /** @return string why the event was not stored, or "stored" / "duplicate" */
    public static function receive(Request $request): string
    {
        if (! StravaConfig::configured()) {
            return 'not_configured'; // nothing is subscribed: store nobody's events
        }
        $e = $request->json()->all();
        $ints = ['subscription_id', 'owner_id', 'object_id', 'event_time'];
        foreach ($ints as $key) {
            if (! is_int($e[$key] ?? null) && ! (is_string($e[$key] ?? null) && ctype_digit($e[$key]))) {
                return 'invalid';
            }
        }
        if (! in_array($e['object_type'] ?? null, ['activity', 'athlete'], true)
            || ! in_array($e['aspect_type'] ?? null, ['create', 'update', 'delete'], true)) {
            return 'invalid';
        }
        $ours = StravaConfig::subscriptionId();
        if ($ours === null) {
            return 'not_subscribed'; // no subscription id on file: nothing can be told from a forgery
        }
        if ((int) $e['subscription_id'] !== $ours) {
            return 'other_subscription';
        }
        $waiting = DB::table('strava_webhook_events')->where('owner_id', (int) $e['owner_id'])->whereNull('processed_at')->count();
        if ($waiting >= self::PENDING_CAP) {
            return 'backlog'; // a flood for one athlete: dropped (the scheduled sync still runs)
        }
        $updates = is_array($e['updates'] ?? null) ? array_slice($e['updates'], 0, 20, true) : null;

        $inserted = DB::table('strava_webhook_events')->insertOrIgnore([
            'subscription_id' => (int) $e['subscription_id'],
            'owner_id' => (int) $e['owner_id'],
            'object_type' => $e['object_type'],
            'object_id' => (int) $e['object_id'],
            'aspect_type' => $e['aspect_type'],
            'event_time' => (int) $e['event_time'],
            'updates' => $updates === null ? null : json_encode($updates, JSON_UNESCAPED_UNICODE),
            'received_at' => now(),
        ]);
        if ($inserted === 0) {
            return 'duplicate';
        }
        $id = DB::table('strava_webhook_events')->where([
            'subscription_id' => (int) $e['subscription_id'], 'owner_id' => (int) $e['owner_id'],
            'object_type' => $e['object_type'], 'object_id' => (int) $e['object_id'],
            'aspect_type' => $e['aspect_type'], 'event_time' => (int) $e['event_time'],
        ])->value('id');
        ProcessStravaEventJob::dispatch((int) $id);

        return 'stored';
    }

    /** Handle one stored event once; returns the outcome written on it. */
    public function process(int $eventId): string
    {
        $event = DB::table('strava_webhook_events')->where('id', $eventId)->first();
        if ($event === null) {
            return 'missing';
        }
        if ($event->processed_at !== null) {
            return (string) $event->outcome;
        }
        $outcome = $this->handle($event);
        DB::table('strava_webhook_events')->where('id', $eventId)->whereNull('processed_at')
            ->update(['processed_at' => now(), 'outcome' => $outcome]);

        return $outcome;
    }

    private function handle(object $event): string
    {
        if (! StravaConfig::configured()) {
            return 'not_configured';
        }
        // whose athlete this is: one user id, read past the scope on purpose (the event has no user)
        $userId = SourceConnection::acrossUsers()->strava()->where('external_account_id', (string) (int) $event->owner_id)->value('user_id');
        $user = $userId === null ? null : User::query()->find((int) $userId);
        if ($user === null) {
            return 'unknown_athlete';
        }

        return UserScope::actingAs($user, function () use ($user, $event): string {
            $account = SourceConnection::query()->strava()->first();
            if ($account === null || $account->credential === null || $account->disconnected_at !== null) {
                return 'not_connected';
            }
            if ($event->object_type === 'athlete') {
                return $this->athleteEvent($account, $event);
            }

            return match ($event->aspect_type) {
                'create' => $this->queueSync($user, 'webhook'),
                'update' => $this->updated($user, (int) $event->object_id),
                'delete' => $this->deleted($user, $account, (int) $event->object_id),
            };
        });
    }

    private function athleteEvent(SourceConnection $account, object $event): string
    {
        $updates = json_decode((string) ($event->updates ?? 'null'), true);
        $authorized = is_array($updates) ? ($updates['authorized'] ?? null) : null;
        if ($authorized !== false && $authorized !== 'false') {
            return 'ignored';
        }
        // a check costs a token rotation and a request: once per account in the window
        if (! Cache::add('strava:webhook-deauth:'.$account->getKey(), 1, self::SYNC_DEBOUNCE)) {
            return 'deauth_debounced';
        }
        // believe Strava, not the body: a token Strava still honours means nothing was revoked
        try {
            $this->tokens->refresh($account, force: true);
            (new StravaClient($this->tokens, $account, 1))->athlete();
        } catch (StravaError $e) {
            if ($e->errorCode === 'token_invalid') {
                $this->connection->forget($account, 'deauthorized');

                return 'deauthorized';
            }
            throw $e;
        }

        return 'still_authorized';
    }

    private function updated(User $user, int $stravaId): string
    {
        // fetch its detail again on the next run (a title, a sport or a privacy change); each
        // activity at most once an hour, and a bounded number a day
        $userId = (int) $user->getKey();
        $known = Activity::query()->where('strava_id', $stravaId)->whereNotNull('detail_synced_at')->exists();
        if ($known && Cache::add("strava:webhook-update:{$userId}:{$stravaId}", 1, 3600)) {
            $key = "strava:webhook-refetch:{$userId}";
            if (RateLimiter::tooManyAttempts($key, self::REFETCHES_PER_DAY)) {
                return 'refetch_capped';
            }
            RateLimiter::hit($key, 86400);
            Activity::query()->where('strava_id', $stravaId)->update(['detail_synced_at' => null]);
        }

        return $this->queueSync($user, 'webhook');
    }

    private function deleted(User $user, SourceConnection $account, int $stravaId): string
    {
        $activity = Activity::query()->where('strava_id', $stravaId)->first();
        if ($activity === null) {
            return 'unknown_activity';
        }
        $key = 'strava:webhook-confirm:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, self::CONFIRMS_PER_HOUR)) {
            return 'confirm_capped'; // the scheduled sync's listing finds it gone, inside its window
        }
        RateLimiter::hit($key, 3600);
        $still = (new StravaClient($this->tokens, $account, 1))->activity($stravaId);
        if ($still !== null) {
            return 'not_deleted';
        }
        $activity->delete();
        DeriveQueue::dispatch($user, []);

        return 'deleted';
    }

    private function queueSync(User $user, string $mode): string
    {
        // StravaSyncJob is unique only until it starts: without this, events in a row would run
        // syncs back to back
        if (! Cache::add('strava:webhook-sync:'.$user->getKey(), 1, self::SYNC_DEBOUNCE)) {
            return 'sync_debounced';
        }
        StravaSyncJob::dispatch((int) $user->getKey(), $mode);

        return 'sync_queued';
    }

    /** A hub.* query value: PHP turns "hub.mode" into "hub_mode"; both spellings are read. */
    private static function hub(Request $request, string $name): ?string
    {
        $value = $request->query("hub_{$name}") ?? $request->query("hub.{$name}");

        return is_string($value) && $value !== '' ? $value : null;
    }
}
