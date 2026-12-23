<?php

use App\Domain\Sources\Data\Grant;
use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSwitch;
use App\Domain\Strava\Budget;
use App\Domain\Strava\StravaSync;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MockStrava;

/*
| One activity source per user: the database refuses a second live
| one, connecting another is refused unless the user said to replace, a switch disconnects the old
| source in the same step and keeps the history, and the new source brings in only what started
| strictly after the anchor (the newest session of either source at the switch).
*/

uses(RefreshDatabase::class);

const SWITCH_SPA = ['Referer' => 'https://app.example.test/'];

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-switch-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $this->raw]);
    Cache::forget(Budget::KEY);
    $this->user = User::factory()->withTwoFactor()->create();
});

afterEach(fn () => File::deleteDirectory($this->raw));

function switchActivity(User $user, string $source, CarbonImmutable $start, array $extra = []): Activity
{
    return Activity::factory()->for($user)->create(array_replace([
        'source' => $source, 'strava_id' => $source === 'strava' ? random_int(10_000, 99_999) : null,
        'garmin_activity_id' => $source === 'garmin' ? random_int(20_000_000, 29_999_999) : null,
        'sport_type' => 'Run', 'start_utc' => $start, 'start_local' => $start->addHour()->format('Y-m-d H:i:s'),
        'local_date' => $start->toDateString(), 'elapsed_time_s' => 3000,
    ], $extra));
}

function switchGrant(string $account = 'guid-1', string $key = 'key-1'): Grant
{
    return new Grant($account, $key, 'jwt-1', now()->toImmutable()->addDay(), now()->toImmutable()->addYear());
}

it('lets the database hold one live source per user, and any number of disconnected ones', function () {
    SourceConnection::factory()->for($this->user)->create();
    expect(fn () => DB::transaction(fn () => SourceConnection::factory()->garmin()->for($this->user)->create()))
        ->toThrow(QueryException::class, 'source_connections_one_live');

    $other = User::factory()->create();
    SourceConnection::factory()->for($other)->disconnected()->create();
    SourceConnection::factory()->garmin()->for($other)->create();
    expect(SourceConnection::acrossUsers()->where('user_id', $other->id)->count())->toBe(2);
});

it('refuses to connect a second source unless the user said to replace the first', function () {
    SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001']);

    expect(fn () => app(SourceSwitch::class)->connect($this->user, SourceProvider::Garmin, switchGrant(), false))
        ->toThrow(fn (SourceError $e) => expect([$e->errorCode, $e->status, $e->extra])->toBe(['source_in_use', 409, ['active' => 'strava']]));
    expect(SourceConnection::forUser($this->user)->live()->sole()->provider)->toBe(SourceProvider::Strava);
});

it('switches in one step: the old source disconnected, the history kept, the anchor set', function () {
    $strava = SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'credential' => 'ref-old', 'access_token' => 'acc-old']);
    $newest = CarbonImmutable::parse('2026-12-20 06:30:00', 'UTC');
    switchActivity($this->user, 'strava', $newest->subDays(3));
    switchActivity($this->user, 'strava', $newest->subHours(5));
    switchActivity($this->user, 'strava', $newest)->delete(); // deleted by the user: still the anchor, so never brought back
    switchActivity($this->user, 'manual', $newest->addDay()); // a manual entry is no source's anchor

    [$garmin, $previous] = app(SourceSwitch::class)->connect($this->user, SourceProvider::Garmin, switchGrant(), true);

    $strava->refresh();
    expect($garmin->provider)->toBe(SourceProvider::Garmin)->and($garmin->isLive())->toBeTrue()
        ->and($garmin->import_from->toIso8601String())->toBe($newest->toIso8601String())
        ->and($garmin->external_account_id)->toBe('guid-1')
        ->and($strava->isLive())->toBeFalse()->and($strava->credential)->toBeNull()->and($strava->access_token)->toBeNull()
        ->and($previous->credential)->toBe('ref-old') // what the caller revokes at Strava
        ->and(Activity::forUser($this->user)->count())->toBe(3);

    // and back: the Garmin key forgotten, Strava live again on its own row
    [$again] = app(SourceSwitch::class)->connect($this->user, SourceProvider::Strava, new Grant('7001', 'ref-new', 'acc-new'), true);
    expect($again->id)->toBe($strava->id)->and(SourceConnection::forUser($this->user)->live()->count())->toBe(1)
        ->and($garmin->refresh()->credential)->toBeNull();
});

it('connects Strava over Garmin only after the user confirms, and then deauthorizes nothing of Garmin\'s', function () {
    $strava = (new MockStrava)->install();
    Queue::fake([StravaSyncJob::class]);
    SourceConnection::factory()->garmin()->for($this->user)->create();
    switchActivity($this->user, 'garmin', CarbonImmutable::parse('2026-12-19 06:30:00', 'UTC'));

    $this->actingAs($this->user)->withHeaders(SWITCH_SPA)->postJson('/api/v1/strava/connect')
        ->assertStatus(409)->assertJsonPath('code', 'source_in_use')->assertJsonPath('active', 'garmin');

    $url = $this->postJson('/api/v1/strava/connect', ['replace' => true])->assertOk()->json('authorize_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $strava->code(), 'state' => $q['state'], 'scope' => 'read,activity:read_all'])
        ->assertCreated()->assertJsonPath('connected', true);

    $live = SourceConnection::forUser($this->user)->live()->sole();
    expect($live->provider)->toBe(SourceProvider::Strava)
        ->and($live->import_from->toDateString())->toBe('2026-12-19')
        ->and(SourceConnection::forUser($this->user)->garmin()->sole()->credential)->toBeNull()
        ->and(Activity::forUser($this->user)->where('source', 'garmin')->count())->toBe(1);
    Queue::assertPushed(StravaSyncJob::class);
});

it('ignores Strava\'s webhook for an athlete whose source is now Garmin', function () {
    $strava = (new MockStrava)->install();
    SourceConnection::factory()->for($this->user)->disconnected()->create(['external_account_id' => '7001']);
    SourceConnection::factory()->garmin()->for($this->user)->create();

    $this->postJson('/api/v1/strava/webhook', ['aspect_type' => 'create', 'event_time' => 1_798_000_000, 'object_id' => 5,
        'object_type' => 'activity', 'owner_id' => 7001, 'subscription_id' => MockStrava::SUBSCRIPTION_ID, 'updates' => new stdClass])->assertOk();

    expect(DB::table('strava_webhook_events')->value('outcome'))->toBe('not_connected')
        ->and($strava->calls())->toBe([]);
});

it('brings in from Strava only what started after the anchor, after a switch back, run after run', function () {
    $strava = (new MockStrava)->install();
    Bus::fake();
    [$access, $refresh] = $strava->grant();
    $anchor = CarbonImmutable::now('UTC')->subDays(1)->setTime(6, 30);
    $at = fn (CarbonImmutable $t) => ['start_date' => $t->format('Y-m-d\TH:i:s\Z'), 'start_date_local' => $t->addHour()->format('Y-m-d\TH:i:s\Z')];
    // Garmin's weeks; its newest session is the anchor
    $older = switchActivity($this->user, 'garmin', $anchor->subDays(2), ['garmin_activity_id' => 555]);
    $newest = switchActivity($this->user, 'garmin', $anchor, ['garmin_activity_id' => 556]);
    SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh,
        'import_from' => $anchor]);
    $strava->activity(901, 40)                                          // long before
        ->activity(902, 3, 'Run', $at($anchor->subDays(2)))            // Garmin's copy of an older session
        ->activity(904, 1, 'Run', $at($anchor))                        // Garmin's copy of the newest: at the anchor, not after it
        ->activity(903, 1, 'Walk', $at($anchor->addHours(2)))          // after the anchor: Strava's
        ->activity(905, 1, 'Run', $at($anchor->addHours(5)));

    $first = app(StravaSync::class)->run($this->user, 'connect');
    // the next run re-lists Strava's own rows over the overlap, which would reach back past the anchor: it stops at it
    $second = app(StravaSync::class)->run($this->user, 'manual');

    expect($first['status'])->toBe('ok')
        ->and($first['counts'])->toMatchArray(['summaries' => 2, 'deleted' => 0])
        ->and($second['counts'])->toMatchArray(['summaries' => 2, 'deleted' => 0])
        ->and(Activity::forUser($this->user)->where('source', 'strava')->orderBy('strava_id')->pluck('strava_id')->all())->toBe([903, 905])
        ->and($older->fresh()->strava_id)->toBeNull()->and($newest->fresh()->strava_id)->toBeNull(); // the Garmin rows are not touched
});
