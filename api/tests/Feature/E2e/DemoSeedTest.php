<?php

use App\Domain\Strength\Payloads\OverviewPayload;
use App\Domain\Strength\Payloads\ProgressPayload;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityStream;
use App\Models\ActivityTrack;
use App\Models\ActivityZoneTime;
use App\Models\AthleteProfile;
use App\Models\BestEffort;
use App\Models\DailyLoad;
use App\Models\HrZone;
use App\Models\Lap;
use App\Models\Race;
use App\Models\Scopes\UserScope;
use App\Models\SessionRpe;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\UserExercise;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoRoute;
use Database\Seeders\DemoRoutes;
use Database\Seeders\DemoSeason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| mp:demo-seed: a synthetic season for a throwaway account, through the real importer and the
| real derive. Only a throwaway with no activities; seeded and reproducible; GPS only in the two
| public places of DemoRoutes. A short season (56 days) keeps the test quick.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-demo-seed-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->travelTo(CarbonImmutable::parse('2026-11-13 20:00:00', 'Europe/Belgrade'));
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

function demoSeed(string $email, array $extra = []): int
{
    return Artisan::call('mp:demo-seed', ['email' => $email, '--seed' => 7, '--days' => 56, '--today' => '2026-11-13'] + $extra);
}

it('fills only a throwaway with no activities, never user 1', function () {
    User::factory()->create(['id' => 1, 'email' => 'e2e-owner@example.com']);
    DB::statement("select setval(pg_get_serial_sequence('users', 'id'), (select max(id) from users))");
    $real = User::factory()->create(['email' => 'someone@example.com']);
    $busy = User::factory()->create(['email' => 'e2e-busy@example.com']);
    Activity::factory()->for($busy)->create();

    expect(demoSeed('e2e-owner@example.com'))->toBe(1)
        ->and(demoSeed($real->email))->toBe(1)
        ->and(demoSeed('e2e-busy@example.com'))->toBe(1)
        ->and(demoSeed('e2e-nobody@example.com'))->toBe(1)
        ->and(Activity::forUser(User::find(1))->count())->toBe(0)
        ->and(Activity::forUser($real)->count())->toBe(0);
});

it('imports and derives a believable season for the throwaway', function () {
    $user = User::factory()->withTwoFactor()->create(['email' => 'e2e-shots-demo-1@example.com']);
    $other = User::factory()->create();

    expect(demoSeed($user->email, ['--json' => true]))->toBe(0);
    $out = json_decode(Artisan::output(), true);

    $activities = Activity::forUser($user)->get();
    $sports = $activities->countBy('sport_type');
    expect($activities->count())->toBe($out['season']['activities'])
        ->and($activities->count())->toBeGreaterThan(35)->toBeLessThan(75)
        ->and($sports->keys()->all())->toContain('Run', 'WeightTraining')
        ->and($activities->min('local_date')->format('Y-m-d'))->toBeGreaterThanOrEqual('2026-09-19')
        ->and($activities->max('local_date')->format('Y-m-d'))->toBeLessThanOrEqual('2026-11-13');

    // missing is not zero: a gym session has no distance and no climb; GPS only outdoors
    $gym = $activities->firstWhere('sport_type', 'WeightTraining');
    expect($gym->distance_m)->toBeNull()->and($gym->elevation_gain_m)->toBeNull()->and($gym->has_gps)->toBeFalse();

    // every GPS point is in one of the two public places
    foreach ($activities->where('has_gps', true) as $a) {
        [$lat, $lon] = DemoSeedTestPoly::first((string) $a->summary_polyline);
        expect($lat)->toBeGreaterThan(46.35)->toBeLessThan(46.38)
            ->and($lon)->toBeGreaterThan(14.07)->toBeLessThan(14.12);
    }

    // the real derive ran: metrics, zone times, tracks, daily loads
    $ids = $activities->pluck('id');
    expect(ActivityMetric::forUser($user)->whereIn('activity_id', $ids)->count())->toBe($activities->count())
        ->and(ActivityZoneTime::forUser($user)->distinct('activity_id')->count('activity_id'))->toBeGreaterThan(30)
        ->and(ActivityTrack::forUser($user)->count())->toBeGreaterThan(20)
        ->and(DailyLoad::forUser($user)->count())->toBeGreaterThan(40)
        ->and(ActivityStream::forUser($user)->count())->toBe($activities->count())
        ->and(Lap::forUser($user)->count())->toBeGreaterThan($activities->count())
        ->and(BestEffort::forUser($user)->count())->toBeGreaterThan(20)
        ->and($out['derive']['failed'])->toBe(0);

    // raw files where the import keeps them
    $first = $activities->first();
    expect(is_file($this->raw."/{$user->id}/activities/{$first->strava_id}.json"))->toBeTrue()
        ->and(is_file($this->raw."/{$user->id}/streams/{$first->strava_id}.json.gz"))->toBeTrue();

    // profile, zones, check-ins, ratings, a past and a future race, one plan
    expect(AthleteProfile::forUser($user)->value('max_hr'))->toBe(190)
        ->and(HrZone::forUser($user)->count())->toBe(5)
        ->and(WellnessCheckin::forUser($user)->count())->toBeGreaterThan(10)
        ->and(SessionRpe::forUser($user)->count())->toBeGreaterThan(5);
    $races = Race::forUser($user)->orderBy('local_date')->get();
    expect($races)->toHaveCount(3) // the past 10K, a C 5K ahead, the A half marathon
        ->and($races[0]->local_date->format('Y-m-d'))->toBeLessThan('2026-11-13')
        ->and($races[1]->local_date->format('Y-m-d'))->toBeGreaterThan('2026-11-13');
    expect(TrainingPlan::forUser($user)->count())->toBe(1);

    // the gym half feeds the Strength page: exercises in every measure, a last session, muscles
    // with a state and muscles never trained, a bench press of ten sets, a front squat done once
    $page = UserScope::actingAs($user, fn () => OverviewPayload::build(Context::for($user)));
    $rows = collect($page['exercises'])->keyBy('name');
    expect($rows->pluck('measure')->unique()->sort()->values()->all())->toBe(['distance', 'reps', 'time', 'weight_reps'])
        ->and($page['last_session'])->not->toBeNull()
        ->and($page['muscles'])->toHaveCount(17)
        ->and(collect($page['muscles'])->whereNotNull('state')->count())->toBeGreaterThan(3)
        ->and(collect($page['muscles'])->firstWhere('muscle', 'neck')['days'])->toBeNull();
    $screen = fn (string $name) => UserScope::actingAs($user, fn () => ProgressPayload::build(
        Context::for($user), UserExercise::query()->findOrFail($rows[$name]['user_exercise_id']), []));
    expect($screen('Barbell Bench Press - Medium Grip')['last']['sets'])->toHaveCount(10)
        ->and($screen('Front Squat (Clean Grip)')['total'])->toBe(0);

    // nothing for anyone else
    expect(Activity::forUser($other)->count())->toBe(0)
        ->and(UserScope::actingAs($other, fn () => OverviewPayload::build(Context::for($other)))['exercises'])->toBe([]);
});

it('writes the same season for the same seed and day', function () {
    $hash = function (): array {
        $dir = sys_get_temp_dir().'/mp-demo-same-'.bin2hex(random_bytes(6));
        (new DemoSeason(11, CarbonImmutable::parse('2026-11-13', 'Europe/Belgrade'), 56))
            ->write($dir, CarbonImmutable::parse('2026-11-13 21:00', 'Europe/Belgrade'));
        $out = [];
        foreach (File::allFiles($dir) as $file) {
            $out[$file->getRelativePathname()] = $file->getExtension() === 'gz'
                ? hash('sha256', (string) gzdecode((string) file_get_contents($file->getPathname())))
                : hash_file('sha256', $file->getPathname());
        }
        File::deleteDirectory($dir);
        ksort($out);

        return $out;
    };

    expect($hash())->toBe($hash());
});

it('keeps both routes inside the public places it names', function () {
    $lake = DemoRoutes::lake();
    $trail = DemoRoutes::trail();
    $heights = array_map(fn (float $m) => $trail->altitudeAt($m), range(0, (int) $trail->length, 10));

    expect($lake->length)->toBeGreaterThan(5500)->toBeLessThan(6200)
        ->and($trail->length)->toBeGreaterThan(8000)->toBeLessThan(10000)
        ->and(DemoRoute::metres($lake->at(0), $lake->at($lake->length)))->toBeLessThan(1.0)
        ->and(DemoRoute::metres($trail->at(0), $trail->at($trail->length)))->toBeLessThan(1.0)
        ->and($lake->altitudeAt(1234.5))->toBe(DemoRoutes::LAKE_ALTITUDE)
        // from the lake's level up to the Mala Osojnica viewpoint (687 m) and back
        ->and(min($heights))->toBeGreaterThanOrEqual(DemoRoutes::LAKE_ALTITUDE)->toBeLessThan(490.0)
        ->and(max($heights))->toBeGreaterThan(650.0)->toBeLessThan(690.0)
        ->and(abs($trail->altitudeAt(0) - $trail->altitudeAt($trail->length)))->toBeLessThan(0.01);
});

/** Decode the first point of an encoded polyline (enough to place an activity). */
final class DemoSeedTestPoly
{
    /** @return array{0: float, 1: float} */
    public static function first(string $poly): array
    {
        $values = [];
        $i = 0;
        while (count($values) < 2) {
            $shift = 0;
            $result = 0;
            do {
                $b = ord($poly[$i++]) - 63;
                $result |= ($b & 0x1F) << $shift;
                $shift += 5;
            } while ($b >= 0x20);
            $values[] = ($result & 1) ? ~($result >> 1) : ($result >> 1);
        }

        return [$values[0] / 1e5, $values[1] / 1e5];
    }
}
