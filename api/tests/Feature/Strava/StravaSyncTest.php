<?php

use App\Domain\Import\Training\RawStore;
use App\Domain\Strava\Budget;
use App\Domain\Strava\RawInbox;
use App\Domain\Strava\StravaError;
use App\Domain\Strava\StravaSync;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Activity;
use App\Models\Lap;
use App\Models\SourceConnection;
use App\Models\SyncRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\MockStrava;

/*
| The sync against MockStrava: summaries, details and streams newest first, written raw to a
| staging folder and ingested through the training importers, the backfill in batches across runs,
| deletions, the shared rate-limit budget and 429, the run's share, a 401 and a dead refresh token.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-strava-sync-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $this->raw]);
    Cache::forget(Budget::KEY);
    $this->user = User::factory()->withTwoFactor()->create();
    $this->strava = (new MockStrava)->install();
    [$access, $refresh] = $this->strava->grant();
    $this->account = SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh]);
    Bus::fake(); // the derive the sync queues is asserted, not run (tests/Feature/Derive covers it)
});

afterEach(fn () => File::deleteDirectory($this->raw));

function stravaRun(User $user, string $mode = 'manual'): array
{
    return app(StravaSync::class)->run($user, $mode);
}

it('syncs a first history: raw files in the raw store layout, rows through the importers, a derive queued', function () {
    $this->strava->activity(101, 40)->activity(102, 3)->activity(103, 1, 'WeightTraining', ['manual' => false]);

    $result = stravaRun($this->user);

    expect($result['status'])->toBe('ok')
        ->and($result['counts'])->toMatchArray(['summaries' => 3, 'details' => 3, 'streams' => 3, 'deleted' => 0, 'pending_details' => 0, 'pending_streams' => 0]);
    $activities = Activity::forUser($this->user)->orderBy('strava_id')->get();
    expect($activities->pluck('strava_id')->all())->toBe([101, 102, 103])
        ->and($activities->every(fn ($a) => $a->detail_synced_at !== null && $a->streams_synced_at !== null))->toBeTrue()
        ->and($activities[0]->raw_path)->toBe('activities/101.json')
        ->and(Lap::forUser($this->user)->where('activity_id', $activities[0]->id)->count())->toBe(1);

    // the raw store holds one record per activity (summary, detail, when each was
    // fetched); the staging folder is empty again
    $record = json_decode(file_get_contents(RawStore::path($this->user, 'activities/102.json')), true);
    expect(array_keys($record))->toContain('summary', 'detail', 'fetched')
        ->and($record['fetched'])->toHaveKeys(['summary', 'detail']);
    $streams = json_decode(gzdecode(file_get_contents(RawStore::path($this->user, 'streams/102.json.gz'))), true);
    expect($streams['empty'])->toBeFalse()->and($streams['streams'])->toHaveKeys(['time', 'heartrate']);
    expect((new RawInbox($this->user))->pending())->toBeFalse();

    $run = SyncRun::forUser($this->user)->sole();
    expect($run->source->value)->toBe('strava')->and($run->status->value)->toBe('ok')->and($run->mode)->toBe('manual')
        ->and($run->requests)->toBe(1 + 3 + 3);
    expect(SourceConnection::forUser($this->user)->sole()->last_synced_at)->not->toBeNull();
    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 3);
});

it('backfills newest first in small batches across runs', function () {
    config(['strava.details_per_run' => 2, 'strava.streams_per_run' => 2]);
    foreach (range(1, 5) as $i) {
        $this->strava->activity(200 + $i, 10 * $i); // 201 newest ... 205 oldest
    }

    $first = stravaRun($this->user);
    expect($first['counts'])->toMatchArray(['summaries' => 5, 'details' => 2, 'streams' => 2, 'pending_details' => 3, 'pending_streams' => 3]);
    expect(Activity::forUser($this->user)->whereNotNull('detail_synced_at')->pluck('strava_id')->sort()->values()->all())->toBe([201, 202]);

    stravaRun($this->user);
    $third = stravaRun($this->user);
    expect($third['counts'])->toMatchArray(['pending_details' => 0, 'pending_streams' => 0])
        ->and(Activity::forUser($this->user)->whereNull('streams_synced_at')->count())->toBe(0);
});

it('anchors the listing on the newest known activity: older history is never listed again', function () {
    $this->strava->activity(301, 200)->activity(302, 30)->activity(303, 2);
    Activity::factory()->for($this->user)->create(['strava_id' => 302, 'source' => 'strava', 'start_utc' => now()->subDays(30)->setTime(6, 30),
        'local_date' => now()->subDays(30)->toDateString(), 'detail_synced_at' => now(), 'streams_synced_at' => now()]);

    $result = stravaRun($this->user);

    // after = 302's start minus 10 days: 302 is listed again (same id, merged), 303 is new, 301 never
    expect($result['counts']['summaries'])->toBe(2)
        ->and($this->strava->calls('GET /activities/301'))->toBe([])
        ->and(Activity::forUser($this->user)->where('strava_id', 301)->exists())->toBeFalse()
        ->and(Activity::forUser($this->user)->where('strava_id', 303)->exists())->toBeTrue();
    $list = collect($this->strava->get('calls'))->first(fn ($c) => str_starts_with($c, 'GET /athlete/activities'));
    expect($list)->not->toBeNull();
});

it('soft-deletes what Strava no longer lists inside the window, and a detail that is a 404', function () {
    $this->strava->activity(401, 5)->activity(402, 3)->activity(403, 1);
    stravaRun($this->user);

    $this->strava->deleteActivity(402);
    $result = stravaRun($this->user);

    expect($result['counts']['deleted'])->toBe(1)
        ->and(Activity::forUser($this->user)->where('strava_id', 402)->exists())->toBeFalse()
        ->and(Activity::forUser($this->user)->withTrashed()->where('strava_id', 402)->sole()->trashed())->toBeTrue()
        ->and(is_file(RawStore::path($this->user, 'activities/402.json')))->toBeTrue(); // raw stays

    // an activity whose detail is still owed and is gone at Strava
    Activity::forUser($this->user)->where('strava_id', 401)->update(['detail_synced_at' => null]);
    $this->strava->deleteActivity(401);
    stravaRun($this->user);
    expect(Activity::forUser($this->user)->where('strava_id', 401)->exists())->toBeFalse();
});

it('keeps a detail fetched before when the summary is listed again, and fetches it again when told', function () {
    $this->strava->activity(501, 2);
    stravaRun($this->user);
    $this->strava->activity(501, 2, 'Run', ['name' => 'Renamed on Strava']);
    stravaRun($this->user);

    // the detail is the richer, later fetch and wins: the summary alone renames nothing
    $record = json_decode(file_get_contents(RawStore::path($this->user, 'activities/501.json')), true);
    expect($record['summary']['name'])->toBe('Renamed on Strava')->and($record['detail']['name'])->toBe('Synthetic Run 501')
        ->and(Activity::forUser($this->user)->where('strava_id', 501)->sole()->name)->toBe('Synthetic Run 501');

    // a webhook "update" clears detail_synced_at: the next run fetches the detail again. That run
    // is a later one (the scheduler's, every 30 minutes), so the summary it lists again carries a
    // new fetch time and the record on file changes: the re-ingest must not mark the old detail
    // fetched again
    Activity::forUser($this->user)->where('strava_id', 501)->update(['detail_synced_at' => null]);
    $this->travel(30)->minutes();
    $result = stravaRun($this->user);
    $activity = Activity::forUser($this->user)->where('strava_id', 501)->sole();
    $record = json_decode(file_get_contents(RawStore::path($this->user, 'activities/501.json')), true);
    expect($result['counts'])->toMatchArray(['details' => 1, 'pending_details' => 0])
        ->and($activity->name)->toBe('Renamed on Strava')
        ->and($activity->detail_synced_at?->toIso8601String())->toBe(now()->utc()->startOfSecond()->toIso8601String())
        ->and($record['detail']['name'])->toBe('Renamed on Strava');
});

it('ingests what an interrupted run left staged before it asks Strava for anything', function () {
    $this->strava->activity(601, 2);
    $inbox = new RawInbox($this->user);
    $inbox->summary(601, $this->strava->get('activities')[601]);
    expect($inbox->pending())->toBeTrue();

    $this->strava->failNext(500, 500, 500, 500); // Strava is down this time
    $result = stravaRun($this->user);

    expect($result['status'])->toBe('failed')
        ->and(Activity::forUser($this->user)->where('strava_id', 601)->exists())->toBeTrue()
        ->and($inbox->pending())->toBeFalse();
});

it('reads both rate limits from the headers and stops before the 15-minute budget is spent', function () {
    foreach (range(1, 6) as $i) {
        $this->strava->activity(700 + $i, $i);
    }
    $this->strava->usage(95); // the read limit is 100 per 15 minutes: 5 left, safety 2

    $result = stravaRun($this->user);

    expect($result['status'])->toBe('partial')->and($result['note'])->toStartWith('rate_limited (short)');
    $budget = Budget::snapshot();
    expect($budget['known'])->toBeTrue()->and($budget['short']['read_limit'])->toBe(100)
        ->and($budget['short_remaining'])->toBeLessThanOrEqual(2)
        ->and(SyncRun::forUser($this->user)->sole()->requests)->toBe(3);
    // what it got is kept, the rest is pending for the next run
    expect(Activity::forUser($this->user)->count())->toBe(6)
        ->and($result['counts']['pending_details'])->toBeGreaterThan(0);
});

it('stops on a 429 and asks nothing more until the window resets', function () {
    $this->strava->activity(801, 1)->failNext(429);

    $first = stravaRun($this->user);
    expect($first['status'])->toBe('partial')->and($first['note'])->toContain('rate_limited');
    $calls = count($this->strava->get('calls'));

    $second = stravaRun($this->user);
    expect($second['note'])->toContain('rate_limited')
        ->and(count($this->strava->get('calls')))->toBe($calls); // not one request

    $this->travelTo(Budget::nextQuarter()->addSecond());
    $third = stravaRun($this->user);
    expect($third['status'])->toBe('ok')->and(Activity::forUser($this->user)->count())->toBe(1);
});

it('ends a run at its share of the budget and leaves the rest to the next run', function () {
    config(['strava.max_requests_per_run' => 3]);
    foreach (range(1, 4) as $i) {
        $this->strava->activity(900 + $i, $i);
    }

    $result = stravaRun($this->user);

    expect($result['status'])->toBe('partial')->and($result['note'])->toBe('run_cap')
        ->and(SyncRun::forUser($this->user)->sole()->requests)->toBe(3)
        ->and(SourceConnection::forUser($this->user)->sole()->last_error)->toBeNull();
});

it('refreshes once on a 401 and carries on; a refresh token Strava refuses fails the run and says so', function () {
    $this->strava->activity(1001, 1)->failNext(401);
    expect(stravaRun($this->user)['status'])->toBe('ok')
        ->and($this->strava->get('token_calls'))->toBe(1);

    $this->strava->revokeAll();
    $result = stravaRun($this->user);
    expect($result['status'])->toBe('failed')->and($result['note'])->toBe('token_invalid')
        ->and(SourceConnection::forUser($this->user)->sole()->last_error)->toBe('token_invalid');
});

it('queues the accounts that are due, and none while Strava\'s window is spent', function () {
    $friend = User::factory()->withTwoFactor()->create();
    SourceConnection::factory()->for($friend)->create(['last_synced_at' => now()->subMinutes(5)]); // fresh, nothing pending
    $this->account->forceFill(['last_synced_at' => now()->subHours(3)])->save();

    $this->artisan('mp:strava-sync')->assertSuccessful();
    Bus::assertDispatchedTimes(StravaSyncJob::class, 1);
    Bus::assertDispatched(StravaSyncJob::class, fn ($job) => $job->userId === $this->user->id && $job->mode === 'scheduled');

    Budget::exhausted(['X-RateLimit-Usage' => '200,300', 'X-RateLimit-Limit' => '200,2000']);
    Bus::fake();
    $this->artisan('mp:strava-sync')->expectsOutputToContain('nothing queued')->assertSuccessful();
    Bus::assertNotDispatched(StravaSyncJob::class);
});

it('does nothing at all without credentials', function () {
    config(['strava.credentials' => []]);
    $this->artisan('mp:strava-sync')->expectsOutputToContain('not configured')->assertSuccessful();
    expect(fn () => stravaRun($this->user))->toThrow(StravaError::class);
    Bus::assertNotDispatched(StravaSyncJob::class);
});

it('never runs two syncs of one user at once', function () {
    $lock = Cache::lock('strava:sync:'.$this->user->id, 60);
    $lock->get();
    expect(stravaRun($this->user)['status'])->toBe('already_running')
        ->and($this->strava->get('calls'))->toBe([]);
    $lock->release();
});
