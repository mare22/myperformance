<?php

use App\Domain\Garmin\GarminTokens;
use App\Domain\Import\Training\RawStore;
use App\Domain\Sources\SourceSync;
use App\Domain\Strava\Budget;
use App\Jobs\Sources\SourceSyncJob;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\BestEffort;
use App\Models\Enums\SourceProvider;
use App\Models\Lap;
use App\Models\SourceConnection;
use App\Models\Split;
use App\Models\SyncRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MockGarmin;
use Tests\Support\MockStrava;

/*
| Garmin as the activity source, through the user's Personal API key, against
| MockGarmin only: connecting (the key checked with one exchange, stored encrypted, never shown),
| the sync (FIT files into the app's streams, laps, splits, efforts and the watch's name), the
| token rules (reused, one exchange an hour, a refused key stops), Garmin's pauses, deletions, a
| switch from Strava and the sessions Strava already brought in.
*/

uses(RefreshDatabase::class);

const GARMIN_SPA = ['Referer' => 'https://app.example.test/'];

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-garmin-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $this->raw]);
    Cache::forget(Budget::KEY);
    RateLimiter::clear(GarminTokens::EXCHANGES_KEY);
    $this->user = User::factory()->withTwoFactor()->create();
    $this->garmin = (new MockGarmin)->install();
});

afterEach(fn () => File::deleteDirectory($this->raw));

/** A live Garmin connection with a token from the mock, as after a connect. */
function garminConnected(User $user, MockGarmin $garmin, array $extra = []): SourceConnection
{
    $jwt = MockGarmin::jwt(MockGarmin::GUID, now()->addDay()->getTimestamp());
    $garmin->s['tokens'][$jwt] = [MockGarmin::GUID, now()->addDay()->getTimestamp()];

    return SourceConnection::factory()->garmin()->for($user)->create(array_replace([
        'external_account_id' => MockGarmin::GUID, 'credential' => MockGarmin::KEY, 'access_token' => $jwt,
        'expires_at' => now()->addDay(), 'token_refreshed_at' => now()->subHours(2),
    ], $extra));
}

function garminRun(User $user, string $mode = 'manual'): array
{
    return app(SourceSync::class)->run($user, SourceProvider::Garmin, $mode);
}

it('connects with a key: one exchange, the key stored encrypted and never shown, the first sync queued', function () {
    Queue::fake([SourceSyncJob::class]);

    $response = $this->actingAs($this->user)->withHeaders(GARMIN_SPA)
        ->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 365])
        ->assertCreated()->assertJsonPath('active', 'garmin')->assertJsonPath('providers.garmin.connected', true);

    expect($response->getContent())->not->toContain(MockGarmin::KEY)->not->toContain('eyJ')
        ->and($this->garmin->s['token_calls'])->toBe(1);
    $connection = SourceConnection::forUser($this->user)->garmin()->sole();
    $raw = (array) DB::table('source_connections')->where('id', $connection->id)->first();
    expect($connection->external_account_id)->toBe(MockGarmin::GUID)
        ->and($connection->credential)->toBe(MockGarmin::KEY)
        ->and($raw['credential'])->not->toContain(MockGarmin::KEY)
        ->and($connection->credential_expires_at->toDateString())->toBe(now()->addDays(365)->toDateString())
        ->and($connection->expires_at->getTimestamp())->toBeGreaterThan(now()->addHours(23)->getTimestamp())
        ->and($connection->toArray())->not->toHaveKeys(['credential', 'access_token']);
    Queue::assertPushed(SourceSyncJob::class, fn ($job) => $job->provider === 'garmin' && $job->mode === 'connect');
});

it('is offered on a new install: the switch is on unless api/.env turns it off', function () {
    // the file as an install reads it, not the value MockGarmin sets for these tests
    expect((require config_path('garmin.php'))['enabled'])->toBeTrue();

    $this->actingAs($this->user)->withHeaders(GARMIN_SPA)
        ->getJson('/api/v1/sources')->assertOk()->assertJsonPath('providers.garmin.available', true);
});

it('refuses a key Garmin does not take, and stays off while Garmin is switched off', function () {
    $this->actingAs($this->user)->withHeaders(GARMIN_SPA)
        ->postJson('/api/v1/sources/garmin', ['api_key' => 'not-a-key', 'key_valid_days' => 90])
        ->assertStatus(422)->assertJsonPath('code', 'key_invalid');
    expect(SourceConnection::forUser($this->user)->count())->toBe(0);

    config(['garmin.enabled' => false]);
    $calls = $this->garmin->s['token_calls'];
    $this->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 90])
        ->assertStatus(409)->assertJsonPath('code', 'not_enabled');
    $this->getJson('/api/v1/sources')->assertOk()->assertJsonPath('providers.garmin.available', false)
        ->assertJsonPath('providers.garmin.reason', 'not_enabled');
    expect($this->garmin->s['token_calls'])->toBe($calls)
        ->and($this->artisan('mp:garmin-sync')->expectsOutputToContain('switched off')->run())->toBe(0);

    config(['garmin.enabled' => true]);
    $this->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 7])->assertStatus(422); // not a validity Garmin offers
});

it('switches from Strava only when told to, and deauthorizes Strava then', function () {
    $strava = new MockStrava;
    config(['strava.credentials' => MockStrava::credentials()]);
    Http::fake(fn (Request $r) => str_contains($r->url(), 'garmin.com') ? $this->garmin->handle($r) : $strava->handle($r));
    Queue::fake([SourceSyncJob::class]);
    [$access, $refresh] = $strava->grant();
    SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh]);

    $this->actingAs($this->user)->withHeaders(GARMIN_SPA)
        ->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 365])
        ->assertStatus(409)->assertJsonPath('code', 'source_in_use')->assertJsonPath('active', 'strava');
    expect($this->garmin->s['token_calls'])->toBe(0); // refused before a single request to Garmin

    $this->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 365, 'replace' => true])
        ->assertCreated()->assertJsonPath('active', 'garmin')->assertJsonPath('revoked_at_strava', true);
    expect($strava->get('deauthorized'))->toBe(1)
        ->and(SourceConnection::forUser($this->user)->strava()->sole()->credential)->toBeNull();
});

it('syncs a first history: FIT files into streams, laps, splits, efforts and the watch\'s name', function () {
    Bus::fake();
    $this->garmin->activity(31, 5, 'trail_running', samples: 200)
        ->activity(32, 2, 'strength_training', samples: 60)
        ->activity(33, 1, 'running', ['manualActivity' => true]);
    garminConnected($this->user, $this->garmin);

    $result = garminRun($this->user, 'connect');

    expect($result['status'])->toBe('ok')
        ->and($result['counts'])->toMatchArray(['summaries' => 3, 'details' => 3, 'streams' => 2, 'deleted' => 0, 'pending_details' => 0, 'pending_streams' => 0])
        ->and($this->garmin->s['token_calls'])->toBe(0); // the connect's token is reused
    $rows = Activity::forUser($this->user)->orderBy('garmin_activity_id')->get()->keyBy('garmin_activity_id');
    expect($rows->keys()->all())->toBe([31, 32, 33])
        ->and($rows[31]->source->value)->toBe('garmin')->and($rows[31]->strava_id)->toBeNull()
        ->and($rows[31]->sport_type)->toBe('TrailRun')->and($rows[31]->device_name)->toBe('Garmin Forerunner 965')
        ->and($rows[31]->avg_cadence)->toBe(85.0) // 170 steps a minute, per leg
        ->and($rows[31]->perceived_exertion)->toBe(6.0)
        ->and($rows[31]->timezone)->toBe('Europe/Belgrade')
        ->and($rows[32]->sport_type)->toBe('WeightTraining')->and($rows[32]->distance_m)->toBeNull()->and($rows[32]->trainer)->toBeTrue()
        ->and($rows[33]->manual)->toBeTrue()->and($rows[33]->streams_available)->toBeNull(); // a manual entry gets no file request
    $stream = ActivityStream::forUser($this->user)->where('activity_id', $rows[31]->id)->sole();
    expect($stream->path)->toBe('garmin/streams/31.json.gz')->and($stream->sample_count)->toBe(200)
        ->and($stream->keys)->toContain('time', 'distance', 'heartrate', 'altitude', 'latlng', 'grade_smooth')
        ->and($rows[31]->streams_available)->toBeTrue()
        ->and(Lap::forUser($this->user)->where('activity_id', $rows[31]->id)->count())->toBe(1)
        ->and(Split::forUser($this->user)->where('activity_id', $rows[31]->id)->count())->toBe(1)
        ->and(BestEffort::forUser($this->user)->where('activity_id', $rows[31]->id)->pluck('name')->all())->toBe(['400m'])
        ->and(Split::forUser($this->user)->where('activity_id', $rows[32]->id)->count())->toBe(0);
    foreach (['garmin/activities/31.json', 'garmin/fit/31.fit', 'garmin/streams/31.json.gz', 'garmin/activities/33.json'] as $file) {
        expect(is_file(RawStore::path($this->user, $file)))->toBeTrue($file);
    }
    $record = json_decode(file_get_contents(RawStore::path($this->user, 'garmin/activities/31.json')), true);
    expect(array_keys($record))->toContain('summary', 'detail', 'fetched');
    $run = SyncRun::forUser($this->user)->sole();
    expect($run->source->value)->toBe('garmin')->and($run->requests)->toBe(1 + 3 + 2);
    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 3);
});

it('lists again only from the newest row, and deletes what Garmin no longer lists', function () {
    Bus::fake();
    $this->garmin->activity(41, 40)->activity(42, 3)->activity(43, 1);
    garminConnected($this->user, $this->garmin);
    garminRun($this->user);

    $this->garmin->deleteActivity(42)->activity(44, 0);
    $result = garminRun($this->user);

    expect($result['counts'])->toMatchArray(['summaries' => 2, 'deleted' => 1])
        ->and(Activity::forUser($this->user)->pluck('garmin_activity_id')->sort()->values()->all())->toBe([41, 43, 44])
        ->and(Activity::forUser($this->user)->withTrashed()->where('garmin_activity_id', 42)->sole()->trashed())->toBeTrue()
        ->and(is_file(RawStore::path($this->user, 'garmin/activities/42.json')))->toBeTrue(); // raw stays
});

it('exchanges the key at most once an hour, and a key Garmin refuses stops every request', function () {
    Bus::fake();
    $this->garmin->activity(51, 1);
    $connection = garminConnected($this->user, $this->garmin, ['expires_at' => now()->addMinutes(30), 'token_refreshed_at' => now()->subHours(23)]);

    garminRun($this->user); // under an hour left: a new token first
    expect($this->garmin->s['token_calls'])->toBe(1);

    $this->garmin->expireTokens();
    $result = garminRun($this->user); // Garmin refuses the token, but one was just made
    expect($result['status'])->toBe('partial')->and($result['note'])->toStartWith('rate_limited (paused) until')
        ->and($this->garmin->s['token_calls'])->toBe(1);

    $this->travel(61)->minutes();
    expect(garminRun($this->user)['status'])->toBe('ok')->and($this->garmin->s['token_calls'])->toBe(2);

    // the key deleted in Garmin Connect
    unset($this->garmin->s['keys'][MockGarmin::KEY]);
    $this->garmin->expireTokens();
    $this->travel(2)->hours();
    $failed = garminRun($this->user);
    expect($failed['status'])->toBe('failed')->and($failed['note'])->toBe('key_invalid')
        ->and($connection->fresh()->last_error)->toBe('key_invalid');
    $calls = $this->garmin->s['token_calls'];
    garminRun($this->user);
    expect($this->garmin->s['token_calls'])->toBe($calls); // no request with a refused key
    $this->artisan('mp:garmin-sync')->expectsOutputToContain('0 Garmin sync run(s) queued of 1')->assertSuccessful();
});

it('pauses when Garmin says too many, longer each time, and the scheduler waits', function () {
    Bus::fake();
    Queue::fake([SourceSyncJob::class]);
    $this->garmin->activity(61, 1);
    $connection = garminConnected($this->user, $this->garmin);

    $this->garmin->failNext(429);
    $result = garminRun($this->user);
    $connection->refresh();
    expect($result['status'])->toBe('partial')->and($result['note'])->toStartWith('rate_limited (paused) until')
        ->and($connection->paused_until->getTimestamp())->toBeGreaterThanOrEqual(now()->addSeconds(600)->getTimestamp())
        ->and($connection->failures)->toBe(1);
    $this->artisan('mp:garmin-sync')->assertSuccessful();
    Queue::assertNothingPushed();

    // the token endpoint blocked too: the pause grows
    $this->travel(2)->hours();
    $this->garmin->expireTokens()->blocked();
    SourceConnection::forUser($this->user)->garmin()->update(['token_refreshed_at' => now()->subHours(3), 'expires_at' => now()->subMinute()]);
    garminRun($this->user);
    expect($connection->fresh()->failures)->toBe(2)
        ->and($connection->fresh()->paused_until->getTimestamp())->toBeGreaterThanOrEqual(now()->addHours(6)->getTimestamp() - 5);
});

it('brings in only what started after the anchor, though Garmin lists whole local days', function () {
    Bus::fake();
    $anchor = CarbonImmutable::now('UTC')->subDays(1)->setTime(6, 30);
    $strava = fn (int $id, CarbonImmutable $t) => Activity::factory()->for($this->user)->create(['source' => 'strava', 'strava_id' => $id,
        'sport_type' => 'Run', 'start_utc' => $t, 'start_local' => $t->addHour()->format('Y-m-d H:i:s'), 'local_date' => $t->toDateString()]);
    $strava(9001, $anchor->subDays(2));
    $strava(9002, $anchor); // Strava's newest: the anchor
    $at = fn (CarbonImmutable $t) => ['startTimeGMT' => $t->format('Y-m-d H:i:s'), 'startTimeLocal' => $t->addHour()->format('Y-m-d H:i:s')];
    $this->garmin->activity(71, 3, 'running', $at($anchor->subDays(2)))     // Strava's older session
        ->activity(74, 1, 'running', $at($anchor->subHours(1)))             // the anchor's day, before it
        ->activity(73, 1, 'running', $at($anchor))                          // Strava's newest: at the anchor, not after it
        ->activity(72, 1, 'walking', $at($anchor->addHours(3)));            // after the anchor: Garmin's
    garminConnected($this->user, $this->garmin, ['import_from' => $anchor]);

    $first = garminRun($this->user, 'connect');
    $second = garminRun($this->user); // own rows now: the overlap would reach back past the anchor, and stops at it

    expect($first['counts'])->toMatchArray(['summaries' => 1, 'deleted' => 0])
        ->and($second['counts'])->toMatchArray(['summaries' => 1, 'deleted' => 0])
        ->and(Activity::forUser($this->user)->where('source', 'garmin')->pluck('garmin_activity_id')->all())->toBe([72])
        ->and(Activity::forUser($this->user)->where('source', 'strava')->count())->toBe(2)
        // and the listing never reaches back past the anchor: every search starts at the anchor's (local) day before
        ->and(collect($this->garmin->s['searches'])->pluck('startDate')->unique()->values()->all())
        ->toBe([$anchor->setTimezone($this->user->timezone ?: config('app.timezone'))->subDay()->toDateString()]);
});

it('keeps each user\'s Garmin to themselves', function () {
    $other = User::factory()->withTwoFactor()->create();
    garminConnected($other, $this->garmin);

    $this->actingAs($this->user)->getJson('/api/v1/sources')->assertOk()
        ->assertJsonPath('active', null)->assertJsonPath('providers.garmin.connected', false)->assertJsonPath('providers.garmin.account', null);
    $this->withHeaders(GARMIN_SPA)->postJson('/api/v1/sources/garmin/sync')->assertStatus(409)->assertJsonPath('code', 'not_connected');
    $this->withHeaders(GARMIN_SPA)->deleteJson('/api/v1/sources/garmin')->assertStatus(409);
    // the other user's Garmin account cannot be connected to this account
    $this->withHeaders(GARMIN_SPA)->postJson('/api/v1/sources/garmin', ['api_key' => MockGarmin::KEY, 'key_valid_days' => 365])
        ->assertStatus(409)->assertJsonPath('code', 'garmin_account_in_use');
    expect(SourceConnection::acrossUsers()->where('user_id', $other->id)->sole()->isLive())->toBeTrue();
});

it('takes a new key for the same Garmin account only, and forgets the key on a disconnect', function () {
    garminConnected($this->user, $this->garmin, ['last_error' => 'key_invalid']);
    $this->garmin->key('new-key', MockGarmin::GUID)->key('foreign-key', 'another-guid');
    $this->actingAs($this->user)->withHeaders(GARMIN_SPA);

    $this->putJson('/api/v1/sources/garmin/key', ['api_key' => 'foreign-key', 'key_valid_days' => 90])
        ->assertStatus(422)->assertJsonPath('code', 'key_other_account');
    $this->putJson('/api/v1/sources/garmin/key', ['api_key' => 'new-key', 'key_valid_days' => 90])->assertOk()
        ->assertJsonPath('providers.garmin.account.last_error', null);
    expect(SourceConnection::forUser($this->user)->garmin()->sole()->credential)->toBe('new-key');

    $this->deleteJson('/api/v1/sources/garmin')->assertOk()->assertJsonPath('active', null);
    expect(SourceConnection::forUser($this->user)->garmin()->sole()->credential)->toBeNull();
});
