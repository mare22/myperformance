<?php

use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSync;
use App\Domain\Strava\Budget;
use App\Jobs\Strava\ProcessStravaEventJob;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Enums\SourceProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\MockStrava;

/*
| What a Strava connection leaves behind, as a snapshot: one scripted life of it -
| connect, a backfill across runs, webhook create, update and delete, a deletion found by the
| listing, a 429 and the window after it, a 401 and its refresh, a deauthorization - recorded as
| everything it leaves behind: the rows, the raw files and their hashes, the sync runs, the
| webhook outcomes, the account, every call MockStrava saw and the jobs queued.
|
| It drives only the outer surface (the HTTP routes, the job classes through the container, plain
| tables), once through StravaSyncJob and once through the provider-neutral SourceSync, and both
| must leave the same snapshot. Regenerate it only on purpose: MP_UPDATE_SNAPSHOTS=1.
*/

uses(RefreshDatabase::class);

const STRAVA_PARITY_SNAPSHOT = __DIR__.'/snapshots/strava-parity.json';
const STRAVA_PARITY_SPA = ['Referer' => 'https://app.example.test/'];

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-strava-parity-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $this->raw,
        'strava.details_per_run' => 2, 'strava.streams_per_run' => 2]);
    Cache::forget(Budget::KEY);
    CarbonImmutable::setTestNow('2026-12-21 10:05:00 UTC');
    $this->travelTo(CarbonImmutable::now());
});

afterEach(function () {
    File::deleteDirectory($this->raw);
    CarbonImmutable::setTestNow();
});

/**
 * Run every queued Strava sync and webhook job, oldest first, as a queue worker would: a unique
 * job's lock is released when it starts (ShouldBeUniqueUntilProcessing), then it is handled
 * through the container. The derive jobs of a queued batch are started the same way but not
 * run: what they compute is not the sync's, and the next sync finds their activities missing.
 */
function parityDrain(): void
{
    $engine = test()->parityEngine;
    $jobs = collect(Bus::dispatched(StravaSyncJob::class))->merge(Bus::dispatched(ProcessStravaEventJob::class))->all();
    foreach (Bus::dispatchedBatches() as $batch) {
        $batch->jobs->each(fn ($job) => (new UniqueLock(Cache::store()))->release($job));
    }
    Bus::fake(); // a fresh recorder: what these jobs queue is drained next
    foreach ($jobs as $job) {
        if ($job instanceof ShouldBeUniqueUntilProcessing) {
            (new UniqueLock(Cache::store()))->release($job);
        }
        if ($engine === 'source' && $job instanceof StravaSyncJob) {
            // the provider-neutral engine itself, as StravaSyncJob runs it (a refusal ends it quietly)
            try {
                app(SourceSync::class)->run(User::query()->findOrFail($job->userId), SourceProvider::Strava, $job->mode);
            } catch (SourceError) {
            }

            continue;
        }
        app()->call([$job, 'handle']);
    }
}

function parityAt(string $at): void
{
    CarbonImmutable::setTestNow($at.' UTC');
    test()->travelTo(CarbonImmutable::now());
}

/** One webhook event as Strava posts it. */
function parityEvent(string $aspect, int $object, int $time, string $type = 'activity', array $updates = []): void
{
    test()->postJson('/api/v1/strava/webhook', [
        'aspect_type' => $aspect, 'event_time' => $time, 'object_id' => $object, 'object_type' => $type,
        'owner_id' => 7001, 'subscription_id' => MockStrava::SUBSCRIPTION_ID, 'updates' => $updates === [] ? new stdClass : $updates,
    ])->assertOk();
}

/** @return array<string, mixed> everything the scripted life left behind, without ids or random tokens */
function paritySnapshot(User $user, MockStrava $strava, string $raw, array $queued): array
{
    $strip = fn (array $row, array $keys) => array_diff_key($row, array_flip($keys));
    $rows = fn (string $sql) => array_map(fn ($r) => (array) $r, DB::select($sql, [$user->id]));

    $activities = $rows('select * from activities where user_id = ? order by strava_id');
    $children = [];
    foreach (['laps' => 'lap_index', 'splits' => 'split_index', 'best_efforts' => 'effort_index'] as $table => $index) {
        $children[$table] = array_map(
            fn ($r) => $strip($r, ['id', 'user_id', 'activity_id', 'created_at', 'updated_at']),
            $rows("select a.strava_id as activity_strava_id, c.* from {$table} c join activities a on a.id = c.activity_id where c.user_id = ? order by a.strava_id, c.{$index}"),
        );
    }
    $files = [];
    $root = $raw.'/'.$user->id;
    foreach (File::allFiles($root) as $file) {
        $files[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($files);
    $account = (array) DB::selectOne('select provider, external_account_id, scopes, connected_at, disconnected_at, last_synced_at,
        last_error, last_error_at, credential is not null as has_credential, access_token is not null as has_access_token
        from source_connections where user_id = ?', [$user->id]);

    return [
        'activities' => array_map(fn ($r) => $strip($r, ['id', 'user_id', 'created_at', 'updated_at']), $activities),
        'children' => $children,
        'streams' => array_map(fn ($r) => $strip($r, ['id', 'user_id', 'activity_id', 'created_at', 'updated_at']),
            $rows('select a.strava_id as activity_strava_id, s.* from activity_streams s join activities a on a.id = s.activity_id where s.user_id = ? order by a.strava_id')),
        'raw_files' => $files,
        'sync_runs' => array_map(fn ($r) => array_replace($strip($r, ['id', 'user_id', 'created_at', 'updated_at']), ['counts' => json_decode((string) $r['counts'], true)]),
            $rows('select * from sync_runs where user_id = ? order by id')),
        'webhook_events' => array_map(fn ($r) => (array) $r, DB::select('select object_type, object_id, aspect_type, event_time, outcome, processed_at is not null as processed from strava_webhook_events order by id')),
        'account' => $account,
        'strava_calls' => $strava->get('calls'),
        'strava_token_calls' => $strava->get('token_calls'),
        'strava_deauthorized' => $strava->get('deauthorized'),
        'budget' => Cache::get(Budget::KEY),
        'queued' => $queued,
    ];
}

function parityQueued(): array
{
    return array_merge(
        array_map(fn (StravaSyncJob $j) => 'sync:'.$j->mode, Bus::dispatched(StravaSyncJob::class)->all()),
        array_map(fn () => 'webhook-event', Bus::dispatched(ProcessStravaEventJob::class)->all()),
        Bus::dispatchedBatches() === [] ? [] : array_map(fn ($b) => 'derive-batch:'.$b->jobs->count(), Bus::dispatchedBatches()),
    );
}

it('leaves exactly the snapshot behind after a scripted life of a Strava connection', function (string $engine) {
    $this->parityEngine = $engine;
    $user = User::factory()->withTwoFactor()->create(['email' => 'parity@example.com']);
    $strava = (new MockStrava)->install();
    $strava->activity(101, 40)->activity(102, 3, 'TrailRun', ['external_id' => 'garmin_ping_555'])
        ->activity(103, 2, 'WeightTraining')->activity(105, 1, 'Ride', ['manual' => true]);
    Bus::fake();
    $queued = [];

    // connect through the SPA's routes; the first sync is queued
    $url = $this->actingAs($user)->withHeaders(STRAVA_PARITY_SPA)->postJson('/api/v1/strava/connect')->assertOk()->json('authorize_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $strava->code(), 'state' => $q['state'], 'scope' => 'read,activity:read_all'])
        ->assertCreated();

    // the first run, then the scheduler's: the backfill goes two details and two streams a run
    $queued[] = parityQueued();
    parityDrain();
    foreach (['2026-12-21 10:17:00', '2026-12-21 10:32:00'] as $at) {
        parityAt($at);
        $this->artisan('mp:strava-sync')->assertSuccessful();
        $queued[] = parityQueued();
        parityDrain();
    }
    $this->postJson('/api/v1/strava/sync')->assertStatus(202);
    $queued[] = parityQueued();
    parityDrain();

    // a new activity and a rename arrive by webhook; then a delete outside the listing window
    parityAt('2026-12-21 11:02:00');
    $strava->activity(104, 0)->activity(102, 3, 'TrailRun', ['external_id' => 'garmin_ping_555', 'name' => 'Renamed on Strava']);
    parityEvent('create', 104, 1_798_000_001);
    parityEvent('update', 102, 1_798_000_002, updates: ['title' => 'Renamed on Strava']);
    parityEvent('create', 104, 1_798_000_001); // Strava's retry: one row
    $queued[] = parityQueued();
    parityDrain();
    $queued[] = parityQueued();
    parityDrain();
    $strava->deleteActivity(101);
    parityEvent('delete', 101, 1_798_000_003);
    $queued[] = parityQueued();
    parityDrain();

    // a deletion the listing finds, inside the window
    parityAt('2026-12-21 11:17:00');
    $strava->deleteActivity(103);
    $this->postJson('/api/v1/strava/sync')->assertStatus(202);
    $queued[] = parityQueued();
    parityDrain();

    // the 15-minute window nearly spent: the run stops; the next window goes on
    parityAt('2026-12-21 12:02:00');
    $strava->activity(106, 0, 'Walk');
    $strava->usage(99);
    $this->postJson('/api/v1/strava/sync')->assertStatus(202);
    $queued[] = parityQueued();
    parityDrain();
    parityAt('2026-12-21 12:17:00');
    $strava->usage(0);
    $strava->failNext(401); // the access token refused once: a refresh, then on
    $this->postJson('/api/v1/strava/sync')->assertStatus(202);
    $queued[] = parityQueued();
    parityDrain();

    // an hour without a sync: the scheduler's poll
    parityAt('2026-12-21 13:20:00');
    $this->artisan('mp:strava-sync')->assertSuccessful();
    $queued[] = parityQueued();
    parityDrain();

    // the athlete revokes the app on strava.com
    parityAt('2026-12-21 13:40:00');
    $strava->revokeAll();
    parityEvent('update', 7001, 1_798_000_010, 'athlete', ['authorized' => 'false']);
    $queued[] = parityQueued();
    parityDrain();

    $actual = json_decode(json_encode(paritySnapshot($user, $strava, $this->raw, $queued), JSON_PRESERVE_ZERO_FRACTION), true);
    if (getenv('MP_UPDATE_SNAPSHOTS') === '1') {
        File::ensureDirectoryExists(dirname(STRAVA_PARITY_SNAPSHOT));
        file_put_contents(STRAVA_PARITY_SNAPSHOT, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n");
    }
    expect(is_file(STRAVA_PARITY_SNAPSHOT))->toBeTrue('no snapshot: run once with MP_UPDATE_SNAPSHOTS=1 and review it');

    $expected = json_decode((string) file_get_contents(STRAVA_PARITY_SNAPSHOT), true);
    foreach (array_keys($expected) as $part) {
        expect($actual[$part] ?? null)->toEqual($expected[$part], "the Strava sync's {$part} changed");
    }
    expect(array_keys($actual))->toBe(array_keys($expected));
})->with(['through StravaSyncJob' => 'job', 'through SourceSync' => 'source']);
