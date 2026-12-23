<?php

use App\Domain\Training\Derive\ActivityDeriver;
use App\Domain\Training\Derive\DeriveQueue;
use App\Jobs\DeriveActivityJob;
use App\Jobs\DeriveDailyLoadJob;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityTrack;
use App\Models\DailyLoad;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Tests\Feature\Derive\DeriveFixture;

/*
| mp:derive --queue: one DeriveActivityJob per activity in a batch that allows failures, and one
| DeriveDailyLoadJob for the user when the batch is over.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-derive-queue-'.bin2hex(random_bytes(6));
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

it('queues one job per activity and the daily load after them', function () {
    Bus::fake();

    $code = Artisan::call('mp:derive', ['user' => $this->user->id, '--all' => true, '--queue' => true, '--json' => true]);
    $out = json_decode(Artisan::output(), true);

    expect($code)->toBe(0)
        ->and($out)->toMatchArray(['queued' => true, 'activities' => 3, 'jobs' => 4, 'mode' => 'all'])
        ->and($out['batch_id'])->toBeString();
    Bus::assertBatched(function (PendingBatch $batch) {
        $ids = $batch->jobs->map(fn (DeriveActivityJob $job) => [$job->userId, $job->activityId])->sortBy(1)->values()->all();

        return $batch->allowsFailures()
            && count($batch->finallyCallbacks()) === 1
            && $ids === collect([$this->run->id, $this->gym->id, $this->walk->id])->sort()->values()
                ->map(fn (int $id) => [$this->user->id, $id])->all();
    });
    expect(ActivityMetric::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('queues the daily load alone when no activity is missing', function () {
    Bus::fake();
    Activity::forUser($this->user)->update(['derived_at' => now()]);
    foreach ([$this->run, $this->gym, $this->walk] as $activity) {
        ActivityMetric::factory()->for($activity)->create(['formula_version' => ActivityDeriver::FORMULA_VERSION]);
        ActivityTrack::factory()->for($activity)->create();
    }

    Artisan::call('mp:derive', ['user' => $this->user->id, '--queue' => true]);

    Bus::assertNothingBatched();
    Bus::assertDispatched(DeriveDailyLoadJob::class, fn (DeriveDailyLoadJob $job) => $job->userId === $this->user->id);
});

it('derives every activity and then the daily load when the batch runs', function () {
    // The test queue is sync: the batch runs here, then its finally callback.
    $result = DeriveQueue::dispatch($this->user, [$this->run->id, $this->gym->id, $this->walk->id]);

    expect($result['jobs'])->toBe(4)
        ->and(ActivityMetric::forUser($this->user)->count())->toBe(3)
        ->and(ActivityTrack::forUser($this->user)->count())->toBe(3)
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0)
        ->and(DailyLoad::forUser($this->user)->count())->toBe(20)   // 2026-03-01 .. 2026-03-20
        ->and(DailyLoad::forUser($this->user)->where('local_date', '2026-03-01')->value('load'))
        ->toBe(ActivityMetric::forUser($this->user)->where('activity_id', $this->run->id)->value('load'));
});

it('derives one activity without touching the daily load, and skips what is gone', function () {
    $other = User::factory()->create();
    $foreign = Activity::factory()->for($other)->create();

    (new DeriveActivityJob($this->user->id, $this->run->id))->handle(app(ActivityDeriver::class));
    expect(ActivityMetric::forUser($this->user)->count())->toBe(1)
        ->and(DailyLoad::forUser($this->user)->count())->toBe(0);

    // Another user's activity id under this user, and a soft-deleted activity: nothing.
    (new DeriveActivityJob($this->user->id, $foreign->id))->handle(app(ActivityDeriver::class));
    $this->gym->delete();
    (new DeriveActivityJob($this->user->id, $this->gym->id))->handle(app(ActivityDeriver::class));
    expect(ActivityMetric::query()->withoutGlobalScopes()->count())->toBe(1);

    DeriveDailyLoadJob::dispatchSync($this->user->id);
    expect(DailyLoad::forUser($this->user)->count())->toBe(20)
        ->and(DailyLoad::forUser($other)->count())->toBe(0)
        ->and((new DeriveDailyLoadJob($this->user->id))->uniqueId())->toBe((string) $this->user->id);
});
