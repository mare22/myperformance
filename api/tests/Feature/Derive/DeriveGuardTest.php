<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\Training\ProfileImporter;
use App\Domain\Profile\Anchors;
use App\Domain\Profile\Zones;
use App\Domain\Training\Derive\ActivityDeriver;
use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\Deriver;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\ZoneSets;
use App\Jobs\DeriveActivityJob;
use App\Jobs\DeriveDailyLoadJob;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityZoneTime;
use App\Models\AthleteProfile;
use App\Models\DailyLoad;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\PendingBatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Derive\DeriveFixture;

/*
| The derive beside a profile that is being edited: a result computed from a profile that changed
| before it was stored is dropped and the activity computed again from the profile in force, and
| an activity whose job still waits on the queue is not queued a second time.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-derive-guard-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00', 'UTC'));
    $this->user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    DeriveFixture::profile($this->user, DeriveFixture::profileJson('A'), '2026-01-01');
    $cases = DeriveFixture::cases();
    $this->run = DeriveFixture::activity($this->user, $cases['flat_run'], '2026-03-01');
    $this->gym = DeriveFixture::activity($this->user, $cases['gym'], '2026-03-03');
    $this->walk = DeriveFixture::activity($this->user, $cases['short_walk'], '2026-03-05');
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

/**
 * Run `$change` where a profile save that commits during a derive's computation lands: just
 * before the transaction that stores the result takes the profile lock. It runs before the
 * first `$times` of those transactions; `locks` counts all of them.
 *
 * @param  Closure(int $n): void  $change
 */
function beforeDeriveStores(int $times, Closure $change): object
{
    $state = (object) ['left' => $times, 'locks' => 0];
    DB::beforeExecuting(function (string $query) use ($state, $change): void {
        if (! str_contains($query, 'pg_advisory_xact_lock_shared')) {
            return;
        }
        $state->locks++;
        if ($state->left > 0) {
            $state->left--;
            $change($state->locks);
        }
    });

    return $state;
}

/** The heart-rate zones in force, in the API's shape, with the lowest zone ending at $top. */
function guardZones(User $user, int $top): array
{
    $zones = array_map(fn ($z) => ['lo' => $z['lo'], 'hi' => $z['hi']], UserScope::actingAs($user, fn () => ZoneSets::load())->on('hr', '2026-03-20')['zones']);
    $zones[0]['hi'] = $zones[1]['lo'] = $top;

    return $zones;
}

/** Seconds of an activity in the lowest heart-rate zone, as stored. */
function guardZ1(User $user, Activity $activity): ?float
{
    return ActivityZoneTime::forUser($user)->where('activity_id', $activity->id)->where('model', 'hr')->where('zone_index', 0)->value('seconds');
}

/** Process the next $n jobs waiting on the database queue. */
function guardWork(int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    }
}

/** How many jobs of a class wait on the database queue. */
function guardWaiting(string $job): int
{
    return DB::table('jobs')->where('payload', 'like', '%'.class_basename($job).'%')->count();
}

it('drops a result computed before a profile save and derives the activity from the profile in force', function () {
    $job = fn () => (new DeriveActivityJob($this->user->id, $this->run->id))->handle(app(ActivityDeriver::class));
    $job();
    expect(guardZ1($this->user, $this->run))->toBe(512.0);

    // the job has read the profile and computed from it; the zones are saved before it stores
    $zones = guardZones($this->user, 120);
    $state = beforeDeriveStores(1, fn () => UserScope::actingAs($this->user,
        fn () => Zones::put(Context::for($this->user), 'hr', ['mode' => 'replace', 'zones' => $zones])));
    $job();

    $stored = guardZ1($this->user, $this->run);
    expect($state->locks)->toBe(2)   // the dropped result, then the one from the new zones
        ->and($stored)->toBeLessThan(512.0)
        ->and($this->run->fresh()->derived_at)->not->toBeNull();

    // a derive that starts after the save stores the same numbers
    $job();
    expect(guardZ1($this->user, $this->run))->toBe($stored);
});

it('stores nothing and leaves the activity missing when the profile changes during every attempt', function () {
    $state = beforeDeriveStores(ActivityDeriver::ATTEMPTS, function (int $n): void {
        AthleteProfile::forUser($this->user)->update(['lthr' => 172 - $n]);
        TrainingProfiles::invalidate($this->user);
    });

    // mp:derive without --queue shares the guard; the newest activity is derived first
    $code = Artisan::call('mp:derive', ['user' => $this->user->id, '--all' => true, '--json' => true]);
    $out = json_decode(Artisan::output(), true);

    expect($code)->toBe(1)
        ->and($out)->toMatchArray(['activities' => 2, 'failed' => 1])
        ->and($out['failures'])->toBe([['activity_id' => $this->walk->id, 'error' => 'ProfileChanged']])
        // the run read the profile once for all three: the other two are computed again as well
        ->and($state->locks)->toBe(ActivityDeriver::ATTEMPTS + 2 + 2)
        ->and($this->walk->fresh()->derived_at)->toBeNull()
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $this->walk->id)->exists())->toBeFalse()
        ->and(Activity::forUser($this->user)->whereNotNull('derived_at')->count())->toBe(2);

    // what was stored for the other two is what a derive after the last save stores
    $hrtss = fn () => ActivityMetric::forUser($this->user)->where('activity_id', $this->run->id)->value('hrtss');
    $stored = $hrtss();
    $deriver = app(Deriver::class);
    $deriver->run($this->user, [$this->run->id]);
    expect($stored)->not->toBeNull()->and($hrtss())->toBe($stored);

    // the next derive of what is missing takes it
    expect($deriver->select($this->user, Deriver::MISSING))->toBe([$this->walk->id]);
    $deriver->run($this->user, [$this->walk->id]);
    expect($this->walk->fresh()->derived_at)->not->toBeNull();
});

it('ends a job whose profile kept changing and queues the activity again, to be derived from the last profile', function () {
    config(['queue.default' => 'database']);
    DeriveQueue::dispatch($this->user, [$this->run->id]);
    $state = beforeDeriveStores(ActivityDeriver::ATTEMPTS, function (int $n): void {
        AthleteProfile::forUser($this->user)->update(['lthr' => 172 - $n]);
        TrainingProfiles::invalidate($this->user);
    });

    guardWork(1);
    expect($state->locks)->toBe(ActivityDeriver::ATTEMPTS)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($this->run->fresh()->derived_at)->toBeNull()
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $this->run->id)->exists())->toBeFalse()
        ->and(guardWaiting(DeriveActivityJob::class))->toBe(1);

    // the job it queued is next, ahead of the first batch's daily load
    guardWork(1);
    $hrtss = fn () => ActivityMetric::forUser($this->user)->where('activity_id', $this->run->id)->value('hrtss');
    $stored = $hrtss();
    expect($state->locks)->toBe(ActivityDeriver::ATTEMPTS + 1)
        ->and($this->run->fresh()->derived_at)->not->toBeNull()
        ->and(guardWaiting(DeriveActivityJob::class))->toBe(0)
        ->and($stored)->not->toBeNull();

    // a derive after the last save stores the same number
    (new DeriveActivityJob($this->user->id, $this->run->id))->handle(app(ActivityDeriver::class));
    expect($hrtss())->toBe($stored);

    guardWork(1);
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('job_batches')->whereNotNull('finished_at')->count())->toBe(2)
        ->and(DailyLoad::forUser($this->user)->count())->toBe(20);
});

it('has every profile writer take the profile lock exclusively before its first write', function () {
    $snapshot = $this->raw.'-snapshot';
    File::ensureDirectoryExists($snapshot.'/config');
    file_put_contents($snapshot.'/config/profile.json', json_encode(array_replace_recursive(DeriveFixture::profileJson('A'), ['hr' => ['threshold' => 165]])));
    DeriveFixture::zoneSet($this->user, DeriveFixture::profileJson('A'), '2026-02-01');
    $ctx = Context::for($this->user);
    $zones = guardZones($this->user, 120);

    $sql = new ArrayObject;
    DB::listen(fn (QueryExecuted $query) => $sql->append($query->sql));

    foreach ([
        'Anchors::put' => fn () => Anchors::put($ctx, ['lthr' => 170], fn () => []),
        'Zones::put' => fn () => Zones::put($ctx, 'hr', ['mode' => 'replace', 'zones' => $zones]),
        'Zones::delete' => fn () => Zones::delete($ctx, 'hr', '2026-02-01'),
        'ProfileImporter::import' => fn () => app(ProfileImporter::class)->import($this->user, new ImportContext($snapshot, $this->raw)),
    ] as $writer => $write) {
        $sql->exchangeArray([]);
        UserScope::actingAs($this->user, $write);

        $statements = $sql->getArrayCopy();
        $lock = array_search('select pg_advisory_xact_lock(?::int, ?::int)', $statements, true);
        $firstWrite = array_key_first(preg_grep('/^\s*(insert|update|delete)\b/i', $statements));
        expect($firstWrite)->not->toBeNull("{$writer} wrote nothing")
            ->and($lock)->not->toBeFalse("{$writer} does not take the profile lock")
            ->and($lock)->toBeLessThan($firstWrite, "{$writer} writes before it takes the profile lock");
    }
    File::deleteDirectory($snapshot);
});

it('does not queue an activity again while its job waits', function () {
    Bus::fake();

    $first = DeriveQueue::dispatch($this->user, [$this->run->id, $this->gym->id]);
    $second = DeriveQueue::dispatch($this->user, [$this->run->id, $this->gym->id, $this->walk->id]);
    $third = DeriveQueue::dispatch($this->user, [$this->run->id, $this->gym->id, $this->walk->id]);

    expect($first['jobs'])->toBe(3)
        ->and($second['jobs'])->toBe(2)
        ->and($third)->toBe(['batch_id' => null, 'jobs' => 0])
        ->and((new DeriveActivityJob($this->user->id, $this->run->id))->uniqueId())->toBe("{$this->user->id}:{$this->run->id}");
    Bus::assertBatchCount(2);
    Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->map(fn (DeriveActivityJob $job) => $job->activityId)->all() === [$this->walk->id]);
    // the daily load belongs to the batches that hold the waiting jobs
    Bus::assertNotDispatched(DeriveDailyLoadJob::class);
});

it('lets an activity be queued again when its batch could not be queued', function () {
    Bus::shouldReceive('batch')->once()->andThrow(new RuntimeException('queue down'));
    expect(fn () => DeriveQueue::dispatch($this->user, [$this->run->id]))->toThrow(RuntimeException::class, 'queue down');

    Bus::fake();
    expect(DeriveQueue::dispatch($this->user, [$this->run->id])['jobs'])->toBe(2);
});

it('queues each missing activity once across profile saves, finishes every batch and derives from the last profile', function () {
    config(['queue.default' => 'database']);
    $this->actingAs($this->user);
    $deriver = app(Deriver::class);

    // a sync queues everything missing; a worker gets through the newest activity
    expect(DeriveQueue::dispatch($this->user, $deriver->select($this->user, Deriver::MISSING))['jobs'])->toBe(4);
    guardWork(1);
    expect($this->walk->fresh()->derived_at)->not->toBeNull()
        ->and(guardWaiting(DeriveActivityJob::class))->toBe(2);

    // a save marks what is derived and asks for everything missing: only the marked one is new
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 170])->assertOk()
        ->assertJsonPath('rederive', ['activities' => 1, 'queued' => true]);
    expect(guardWaiting(DeriveActivityJob::class))->toBe(3);

    // a second save right behind it marks nothing new and queues nothing
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => guardZones($this->user, 120)])->assertOk()
        ->assertJsonPath('rederive', ['activities' => 0, 'queued' => false]);
    expect(guardWaiting(DeriveActivityJob::class))->toBe(3);

    // one more activity is derived, a third save marks it: again one new job
    guardWork(1);
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 171])->assertOk()
        ->assertJsonPath('rederive', ['activities' => 1, 'queued' => true]);
    expect(guardWaiting(DeriveActivityJob::class))->toBe(3);

    // the queue drains: every batch finishes, the daily load follows, the numbers are the last profile's
    guardWork(3);
    expect(guardWaiting(DeriveActivityJob::class))->toBe(0)
        ->and(guardWaiting(DeriveDailyLoadJob::class))->toBe(1);
    guardWork(1);
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('job_batches')->count())->toBe(3)
        ->and(DB::table('job_batches')->whereNotNull('finished_at')->where('pending_jobs', 0)->count())->toBe(3)
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0)
        ->and(guardZ1($this->user, $this->run))->toBeLessThan(512.0)
        ->and(DailyLoad::forUser($this->user)->count())->toBe(20);

    // a job that has started no longer stands in the way of a new one
    expect(DeriveQueue::dispatch($this->user, [$this->run->id, $this->gym->id, $this->walk->id])['jobs'])->toBe(4);
});
