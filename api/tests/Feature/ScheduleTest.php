<?php

use App\Jobs\DeriveDailyLoadJob;
use App\Jobs\Sources\SourceSyncJob;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Activity;
use App\Models\DailyLoad;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;

/*
| The scheduler: every user's daily load gains its new day just after their midnight, the Redis
| alarm runs, and the long queue outlasts the syncs that run on it.
*/

uses(RefreshDatabase::class);

/** @return list<Event> */
function scheduledEvents(): array
{
    Artisan::call('schedule:list'); // loads routes/console.php into the schedule

    return app(Schedule::class)->events();
}

it('schedules the midnight daily load and the Redis alarm', function () {
    $events = collect(scheduledEvents());

    $daily = $events->first(fn (Event $e) => str_contains((string) $e->command, 'mp:daily-loads'));
    $redis = $events->first(fn (Event $e) => str_contains((string) $e->command, 'mp:redis-memory'));

    expect($daily)->not->toBeNull()
        ->and($daily->expression)->toBe('5 * * * *')
        ->and($redis)->not->toBeNull()
        ->and($redis->expression)->toBe('*/5 * * * *');
});

it('gives the long queue a worker timeout above every sync job and below its retry_after', function () {
    $timeout = config('horizon.defaults.supervisor-long.timeout');

    expect(config('horizon.defaults.supervisor-long.connection'))->toBe('redis-long')
        ->and(config('queue.connections.redis-long.retry_after'))->toBeGreaterThan($timeout)
        ->and((new StravaSyncJob(1))->timeout)->toBeLessThanOrEqual($timeout)
        ->and((new SourceSyncJob(1, 'garmin'))->timeout)->toBeLessThanOrEqual($timeout);
});

it('queues the daily load for the users whose local day just began', function () {
    // 23:05 UTC on a winter day: 00:05 in Belgrade, 18:05 in New York, 07:05 in Tokyo
    $this->travelTo(CarbonImmutable::parse('2026-01-14 23:05:00', 'UTC'));
    $belgrade = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    $newYork = User::factory()->create(['timezone' => 'America/New_York']);
    $noActivities = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    foreach ([$belgrade, $newYork] as $user) {
        Activity::factory()->for($user)->create();
    }
    Bus::fake();

    Artisan::call('mp:daily-loads');

    Bus::assertDispatchedTimes(DeriveDailyLoadJob::class, 1);
    Bus::assertDispatched(DeriveDailyLoadJob::class, fn (DeriveDailyLoadJob $job) => $job->userId === $belgrade->id);

    Artisan::call('mp:daily-loads', ['--all' => true]);
    Bus::assertDispatched(DeriveDailyLoadJob::class, fn (DeriveDailyLoadJob $job) => $job->userId === $newYork->id);
    Bus::assertNotDispatched(DeriveDailyLoadJob::class, fn (DeriveDailyLoadJob $job) => $job->userId === $noActivities->id);
});

it('rebuilds the daily load to the user\'s new today when the job runs', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-09 23:05:00', 'UTC')); // 00:05 on 03-10 in Belgrade
    $user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    Activity::factory()->for($user)->create(['local_date' => '2026-03-01']);

    Artisan::call('mp:daily-loads'); // the test queue is sync: the job runs here

    expect(substr((string) DailyLoad::forUser($user)->max('local_date'), 0, 10))->toBe('2026-03-10')
        ->and(DailyLoad::forUser($user)->count())->toBe(10);
});
