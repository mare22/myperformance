<?php

use App\Domain\Strava\Budget;
use App\Domain\Strava\Webhook;
use App\Jobs\Strava\ProcessStravaEventJob;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Activity;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\MockStrava;

/*
| Strava's webhook: the GET verification answers only our verify token; a POST event is stored
| once (idempotent) and processed on the queue, where nothing in its body is trusted - a delete
| and a deauthorization are confirmed with Strava first. The endpoint is public (no session).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget(Budget::KEY);
    $this->strava = (new MockStrava)->install();
    $this->user = User::factory()->withTwoFactor()->create();
    [$access, $refresh] = $this->strava->grant();
    $this->account = SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh]);
});

function stravaEvent(array $overrides = []): array
{
    return array_replace([
        'aspect_type' => 'create', 'event_time' => 1_700_000_000, 'object_id' => 5555, 'object_type' => 'activity',
        'owner_id' => 7001, 'subscription_id' => 99, 'updates' => new stdClass,
    ], $overrides);
}

it('echoes the challenge to our verify token only (both spellings of hub.*)', function () {
    $this->getJson('/api/v1/strava/webhook?hub.mode=subscribe&hub.verify_token='.MockStrava::VERIFY_TOKEN.'&hub.challenge=abc123')
        ->assertOk()->assertExactJson(['hub.challenge' => 'abc123']);
    $this->getJson('/api/v1/strava/webhook?hub_mode=subscribe&hub_verify_token='.MockStrava::VERIFY_TOKEN.'&hub_challenge=xyz')
        ->assertOk()->assertExactJson(['hub.challenge' => 'xyz']);

    $this->getJson('/api/v1/strava/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=abc')->assertForbidden();
    $this->getJson('/api/v1/strava/webhook?hub.mode=unsubscribe&hub.verify_token='.MockStrava::VERIFY_TOKEN.'&hub.challenge=abc')->assertForbidden();
    config(['strava.credentials' => []]);
    $this->getJson('/api/v1/strava/webhook?hub.mode=subscribe&hub.verify_token=&hub.challenge=abc')->assertForbidden();
});

it('stores an event once however often Strava sends it, and queues it once', function () {
    Bus::fake([ProcessStravaEventJob::class]);

    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertOk();
    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertOk();
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['event_time' => 1_700_000_001]))->assertOk();

    expect(DB::table('strava_webhook_events')->count())->toBe(2);
    Bus::assertDispatchedTimes(ProcessStravaEventJob::class, 2);
});

it('refuses a malformed event, ignores another subscription\'s and stores nothing while not configured', function () {
    Bus::fake([ProcessStravaEventJob::class]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['object_type' => 'segment']))->assertStatus(422);
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['owner_id' => 'x']))->assertStatus(422);

    config(['strava.credentials' => MockStrava::credentials() + ['subscription_id' => 99]]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['subscription_id' => 12]))->assertOk();
    config(['strava.credentials' => []]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertNotFound()->assertJsonPath('code', 'not_configured');
    expect(DB::table('strava_webhook_events')->count())->toBe(0);
    Bus::assertNotDispatched(ProcessStravaEventJob::class);
});

it('queues a sync of the athlete\'s user for a new activity, once per event', function () {
    Bus::fake([StravaSyncJob::class]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertOk(); // processed inline (sync queue)

    Bus::assertDispatched(StravaSyncJob::class, fn ($job) => $job->userId === $this->user->id && $job->mode === 'webhook');
    $event = DB::table('strava_webhook_events')->sole();
    expect($event->outcome)->toBe('sync_queued')->and($event->processed_at)->not->toBeNull();

    // processing the same event again changes nothing
    Bus::fake([StravaSyncJob::class]);
    expect(app(Webhook::class)->process((int) $event->id))->toBe('sync_queued');
    Bus::assertNotDispatched(StravaSyncJob::class);
});

it('fetches an updated activity\'s detail again on the next run', function () {
    Bus::fake([StravaSyncJob::class]);
    $activity = Activity::factory()->for($this->user)->create(['strava_id' => 5555, 'detail_synced_at' => now()]);

    $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'update', 'updates' => ['title' => 'New title']]))->assertOk();

    expect(Activity::forUser($this->user)->find($activity->id)->detail_synced_at)->toBeNull();
    Bus::assertDispatched(StravaSyncJob::class);
});

it('deletes an activity only when Strava confirms it is gone', function () {
    Bus::fake([StravaSyncJob::class]);
    $this->strava->activity(5555, 1);
    $activity = Activity::factory()->for($this->user)->create(['strava_id' => 5555]);

    // forged: Strava still has it
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'delete']))->assertOk();
    expect(Activity::forUser($this->user)->find($activity->id))->not->toBeNull()
        ->and(DB::table('strava_webhook_events')->value('outcome'))->toBe('not_deleted');

    $this->strava->deleteActivity(5555);
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'delete', 'event_time' => 1_700_000_100]))->assertOk();
    expect(Activity::forUser($this->user)->find($activity->id))->toBeNull()
        ->and(Activity::forUser($this->user)->withTrashed()->find($activity->id)->trashed())->toBeTrue();
});

it('forgets the tokens on a deauthorization only when Strava refuses them', function () {
    $deauth = stravaEvent(['object_type' => 'athlete', 'object_id' => 7001, 'aspect_type' => 'update', 'updates' => ['authorized' => 'false']]);

    // forged: the grant still works
    $this->postJson('/api/v1/strava/webhook', $deauth)->assertOk();
    expect(SourceConnection::forUser($this->user)->sole()->credential)->not->toBeNull()
        ->and(DB::table('strava_webhook_events')->value('outcome'))->toBe('still_authorized');

    // a second check inside the window spends nothing
    $this->postJson('/api/v1/strava/webhook', ['event_time' => 1_700_000_150] + $deauth)->assertOk();
    expect(DB::table('strava_webhook_events')->orderByDesc('id')->value('outcome'))->toBe('deauth_debounced');

    $this->travel(Webhook::SYNC_DEBOUNCE + 1)->seconds();
    $this->strava->revokeAll();
    $this->postJson('/api/v1/strava/webhook', ['event_time' => 1_700_000_200] + $deauth)->assertOk();
    $account = SourceConnection::forUser($this->user)->sole();
    expect($account->credential)->toBeNull()->and($account->access_token)->toBeNull()
        ->and($account->disconnected_at)->not->toBeNull()->and($account->last_error)->toBe('deauthorized');
});

it('ignores events for an unknown athlete and a disconnected account', function () {
    Bus::fake([StravaSyncJob::class]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['owner_id' => 123]))->assertOk();
    expect(DB::table('strava_webhook_events')->orderByDesc('id')->value('outcome'))->toBe('unknown_athlete');

    $this->account->forceFill(['credential' => null, 'access_token' => null, 'disconnected_at' => now()])->save();
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['event_time' => 3]))->assertOk();
    expect(DB::table('strava_webhook_events')->orderByDesc('id')->value('outcome'))->toBe('not_connected');

    Bus::assertNotDispatched(StravaSyncJob::class);
    expect($this->strava->calls('GET'))->toBe([]);
});

it('puts an event back while Strava\'s window is spent', function () {
    $this->strava->activity(5555, 1)->deleteActivity(5555);
    Activity::factory()->for($this->user)->create(['strava_id' => 5555]);
    Budget::exhausted(['X-RateLimit-Usage' => '200,300', 'X-RateLimit-Limit' => '200,2000']);

    $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'delete']))->assertOk();

    expect(DB::table('strava_webhook_events')->sole()->processed_at)->toBeNull()
        ->and(Activity::forUser($this->user)->where('strava_id', 5555)->exists())->toBeTrue();
});

it('queues at most one sync in five minutes for a flood of forged creates', function () {
    Bus::fake([StravaSyncJob::class]);
    // as a worker would: each queued sync starts at once and gives up its uniqueness, so only the
    // debounce stands between a flood and syncs back to back
    $started = fn () => (new UniqueLock(Cache::store()))->release(new StravaSyncJob($this->user->id, 'webhook'));
    for ($i = 0; $i < 100; $i++) {
        $this->postJson('/api/v1/strava/webhook', stravaEvent(['event_time' => 1_700_000_000 + $i, 'object_id' => 9000 + $i]))->assertOk();
        $started();
    }
    Bus::assertDispatchedTimes(StravaSyncJob::class, 1);
    expect(DB::table('strava_webhook_events')->where('outcome', 'sync_debounced')->count())->toBe(99);

    $this->travel(Webhook::SYNC_DEBOUNCE + 1)->seconds();
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['event_time' => 1_700_001_000]))->assertOk();
    Bus::assertDispatchedTimes(StravaSyncJob::class, 2);
});

it('keeps at most PENDING_CAP events of one athlete waiting, and stores nothing before the subscription id is set', function () {
    Bus::fake([ProcessStravaEventJob::class]);
    for ($i = 0; $i < Webhook::PENDING_CAP + 10; $i++) {
        $this->postJson('/api/v1/strava/webhook', stravaEvent(['event_time' => 1_700_000_000 + $i]))->assertOk();
    }
    expect(DB::table('strava_webhook_events')->count())->toBe(Webhook::PENDING_CAP);
    // another athlete is not held up by it
    $this->postJson('/api/v1/strava/webhook', stravaEvent(['owner_id' => 7002]))->assertOk();
    expect(DB::table('strava_webhook_events')->where('owner_id', 7002)->count())->toBe(1);

    DB::table('strava_webhook_events')->delete();
    config(['strava.credentials' => array_diff_key(MockStrava::credentials(), ['subscription_id' => true])]);
    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertNotFound();
    expect(DB::table('strava_webhook_events')->count())->toBe(0);
});

it('refetches an updated activity at most once an hour, and bounds the deletes it confirms with Strava', function () {
    Bus::fake([StravaSyncJob::class]);
    $activity = Activity::factory()->for($this->user)->create(['strava_id' => 5555, 'detail_synced_at' => now()]);
    $update = fn (int $t) => $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'update', 'event_time' => $t]))->assertOk();

    $update(1);
    Activity::forUser($this->user)->whereKey($activity->id)->update(['detail_synced_at' => now()]); // the sync fetched it
    $update(2);
    expect(Activity::forUser($this->user)->find($activity->id)->detail_synced_at)->not->toBeNull(); // not again within the hour

    // deletes: each confirmation is a request; past the hour's bound none is made
    $this->strava->activity(5555, 1);
    for ($i = 0; $i < Webhook::CONFIRMS_PER_HOUR + 5; $i++) {
        $this->postJson('/api/v1/strava/webhook', stravaEvent(['aspect_type' => 'delete', 'event_time' => 100 + $i]))->assertOk();
    }
    expect(collect($this->strava->calls('GET'))->filter(fn ($c) => str_contains((string) $c, '/activities/5555'))->count())->toBe(Webhook::CONFIRMS_PER_HOUR)
        ->and(DB::table('strava_webhook_events')->where('outcome', 'confirm_capped')->count())->toBe(5)
        ->and(Activity::forUser($this->user)->find($activity->id))->not->toBeNull();
});

it('answers the webhook without a session or a user', function () {
    $this->postJson('/api/v1/strava/webhook', stravaEvent())->assertOk()->assertCookieMissing('__Host-mp_session');
});
