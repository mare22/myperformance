<?php

use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Derive\ActivityDeriver;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityTrack;
use App\Models\ActivityZoneTime;
use App\Models\DailyLoad;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Derive\DeriveFixture;
use Tests\Unit\Analytics\Golden;

/*
| mp:derive against the golden stream and route cases: what lands in activity_metrics,
| activity_zone_times, activity_tracks and daily_loads must be the reference outputs for
| the same inputs (Golden's tolerance), and the selection, scoping and failure rules must hold.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-derive-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    // 23:30 UTC is already the next day in Belgrade: "today" must be the user's.
    $this->travelTo(CarbonImmutable::parse('2026-03-31 23:30:00', 'UTC'));
    $this->user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    DeriveFixture::profile($this->user, DeriveFixture::profileJson('A'), '2026-01-01');

    // One activity per golden stream case, one day apart from 2026-03-01; two carry a route.
    $this->cases = DeriveFixture::cases();
    $this->tracks = DeriveFixture::tracks();
    $this->activities = [];
    $day = CarbonImmutable::parse('2026-03-01');
    foreach (array_values($this->cases) as $i => $case) {
        $latlng = $case['name'] === 'flat_run' ? $this->tracks['stream']['latlng'] : null;
        $polyline = match ($case['name']) {
            'flat_run' => $this->tracks['stream']['polyline'],
            'hilly_trail' => $this->tracks['polyline']['polyline'],
            default => null,
        };
        $this->activities[$case['name']] = DeriveFixture::activity(
            $this->user, $case, $day->addDays($i)->format('Y-m-d'), $latlng, ['summary_polyline' => $polyline],
        );
    }
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

/** Run mp:derive and return [exit code, decoded --json output]. */
function deriveRun(array $arguments): array
{
    $code = Artisan::call('mp:derive', $arguments + ['--json' => true]);

    return [$code, json_decode(Artisan::output(), true)];
}

it('stores the reference metrics and zone time for every stream case', function () {
    [$code, $out] = deriveRun(['user' => $this->user->id, '--all' => true]);

    expect($code)->toBe(0)
        ->and($out['activities'])->toBe(16)
        ->and($out['failed'])->toBe(0)
        ->and($out['mode'])->toBe('all');

    foreach ($this->cases as $name => $case) {
        $activity = $this->activities[$name];
        $expected = $case['derive']['A'];
        $row = ActivityMetric::forUser($this->user)->where('activity_id', $activity->id)->firstOrFail();

        foreach (ActivityDeriver::COLUMNS as $key => $column) {
            $value = $column === 'load_source' ? $row->load_source->value : $row->{$column};
            Golden::assertMatches($expected['metrics'][$key], $value, "{$name}.{$column}");
        }
        expect($row->formula_version)->toBe(ActivityDeriver::FORMULA_VERSION)
            ->and($row->computed_at)->not->toBeNull()
            ->and($row->ngp_speed_mps === null)->toBe($expected['metrics']['gap_average_speed'] === null, "{$name} ngp");

        // Zone indices are 0-based (the zone set's own index); the fixtures count from 1.
        $zones = ActivityZoneTime::forUser($this->user)->where('activity_id', $activity->id)
            ->orderBy('model')->orderBy('zone_index')->get()
            ->map(fn ($z) => ['model' => $z->model->value, 'zone_index' => $z->zone_index + 1, 'zone_name' => $z->zone_name, 'seconds' => $z->seconds])
            ->all();
        $want = $expected['zone_time'];
        usort($want, fn ($a, $b) => [$a['model'], $a['zone_index']] <=> [$b['model'], $b['zone_index']]);
        Golden::assertMatches($want, $zones, "{$name} zone time");

        expect(Activity::forUser($this->user)->find($activity->id)->derived_at)->not->toBeNull();
    }
});

it('stores no GAP, NGP, decoupling or EF off foot, and keeps them on foot', function () {
    $case = $this->cases['flat_run'];
    $ride = DeriveFixture::activity($this->user, ['sport_type' => 'Ride'] + $case, '2026-03-30');
    $walk = DeriveFixture::activity($this->user, ['sport_type' => 'Walk'] + $case, '2026-03-30');
    deriveRun(['user' => $this->user->id, '--all' => true]);

    $metrics = fn (Activity $a) => ActivityMetric::forUser($this->user)->where('activity_id', $a->id)->firstOrFail();
    foreach (['gap_avg_speed_mps', 'gap_distance_m', 'ngp_speed_mps', 'decoupling_pct', 'efficiency_factor'] as $column) {
        expect($metrics($ride)->{$column})->toBeNull("Ride {$column}")
            ->and($metrics($this->activities['flat_run'])->{$column})->not->toBeNull("Run {$column}")
            ->and($metrics($walk)->{$column})->not->toBeNull("Walk {$column}");
    }
    // what is not a pace stays: load from heart rate, the climbing rate, the altitude
    expect($metrics($ride)->hrtss)->not->toBeNull()
        ->and($metrics($ride)->vam_m_per_h)->toBe($metrics($this->activities['flat_run'])->vam_m_per_h)
        ->and(ActivityDeriver::FORMULA_VERSION)->toBe(2);
});

it('stores the route track and card shape, from the stream first and the polyline second', function () {
    deriveRun(['user' => $this->user->id, '--all' => true]);

    $check = function (string $activity, string $case) {
        $row = ActivityTrack::forUser($this->user)->where('activity_id', $this->activities[$activity]->id)->firstOrFail();
        $expected = $this->tracks[$case]['expected'];
        Golden::assertMatches($expected, [
            'track' => $row->getAttribute('track'),
            'points' => $row->points,
            'bounds' => $row->getAttribute('bounds'),
            'source' => $row->source?->value,
            'shape' => $row->shape,
            'shape_pts' => $row->shape_points,
            'shape_breaks' => $row->shape_breaks,
            'shape_aspect' => $row->shape_aspect,
            'span_m' => $row->span_m,
        ], "{$activity} track");
    };

    $check('flat_run', 'stream');
    $check('hilly_trail', 'polyline');
    $check('gym', 'nothing');
    $check('none', 'nothing');
    expect(ActivityTrack::forUser($this->user)->count())->toBe(16);
});

it('derives an activity whose watch had no GPS fix for a while, with the map of the rest and the same load', function () {
    $latlng = $this->tracks['stream']['latlng'];
    $whole = $this->activities['flat_run'];
    $gappy = DeriveFixture::activity($this->user, $this->cases['flat_run'], $whole->local_date->format('Y-m-d'),
        [null, null, ...array_slice($latlng, 0, 40), null, ...array_slice($latlng, 40)]);

    [$code] = deriveRun(['user' => $this->user->id, '--activity' => "{$whole->id},{$gappy->id}"]);

    $track = fn (Activity $a) => ActivityTrack::forUser($this->user)->where('activity_id', $a->id)->firstOrFail()
        ->only(['source', 'track', 'points', 'bounds', 'shape']);
    $load = fn (Activity $a) => ActivityMetric::forUser($this->user)->where('activity_id', $a->id)->value('load');
    expect($code)->toBe(0)
        ->and($gappy->refresh()->derived_at)->not->toBeNull()
        ->and($track($gappy))->toEqual($track($whole))
        ->and($track($gappy)['points'])->toBeGreaterThan(1)
        ->and($load($gappy))->not->toBeNull()->toEqual($load($whole));
});

it('rebuilds the daily load to today in the user\'s time zone', function () {
    [, $out] = deriveRun(['user' => $this->user->id, '--all' => true]);

    // Each case is alone on its day, so the day's load is the case's reference load.
    $daily = [];
    $unloaded = [];
    $date = CarbonImmutable::parse('2026-03-01');
    foreach (array_values($this->cases) as $i => $case) {
        $key = $date->addDays($i)->format('Y-m-d');
        $daily[$key] = $case['derive']['A']['metrics']['load'] ?? 0.0;
        $unloaded[$key] = $case['derive']['A']['metrics']['load'] === null ? 1 : 0;
    }
    $expected = Load::buildCurves($daily, '2026-03-01', '2026-04-01');

    $rows = DailyLoad::forUser($this->user)->orderBy('local_date')->get();
    expect($out['daily_loads'])->toBe(32)
        ->and($rows)->toHaveCount(32)
        ->and($rows->first()->local_date->format('Y-m-d'))->toBe('2026-03-01')
        ->and($rows->last()->local_date->format('Y-m-d'))->toBe('2026-04-01');

    foreach ($rows as $i => $row) {
        $key = $row->local_date->format('Y-m-d');
        Golden::assertMatches($expected[$i], [
            'local_date' => $key, 'load' => $row->load, 'ctl' => $row->ctl, 'atl' => $row->atl, 'tsb' => $row->tsb,
            'acwr' => $row->acwr, 'ramp_pct' => $row->ramp_pct, 'monotony' => $row->monotony, 'strain' => $row->strain,
        ], "daily {$key}");
        expect($row->activity_count)->toBe(isset($daily[$key]) ? 1 : 0, "count {$key}")
            ->and($row->unloaded_count)->toBe($unloaded[$key] ?? 0, "unloaded {$key}");
    }
    // A rest day is a real zero, an unloaded activity's day a floor.
    expect(DailyLoad::forUser($this->user)->where('local_date', '2026-03-25')->first()->load)->toBe(0.0)
        ->and(DailyLoad::forUser($this->user)->where('unloaded_count', 1)->count())->toBe(1);
});

it('derives only what is missing by default', function () {
    deriveRun(['user' => $this->user->id, '--all' => true]);
    [, $again] = deriveRun(['user' => $this->user->id]);
    expect($again['activities'])->toBe(0)->and($again['mode'])->toBe('missing')
        ->and($again['daily_loads'])->toBe(32);

    // A changed raw file (the import clears derived_at), a lost track row, an older formula.
    Activity::forUser($this->user)->whereKey($this->activities['flat_run']->id)->update(['derived_at' => null]);
    ActivityTrack::forUser($this->user)->where('activity_id', $this->activities['gym']->id)->delete();
    ActivityMetric::forUser($this->user)->where('activity_id', $this->activities['intervals']->id)
        ->update(['formula_version' => ActivityDeriver::FORMULA_VERSION - 1]);
    $before = ActivityMetric::forUser($this->user)->where('activity_id', $this->activities['treadmill']->id)->value('computed_at');

    [$code, $out] = deriveRun(['user' => $this->user->id, '--only-missing' => true]);
    expect($code)->toBe(0)->and($out['activities'])->toBe(3)
        ->and(ActivityTrack::forUser($this->user)->where('activity_id', $this->activities['gym']->id)->exists())->toBeTrue()
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $this->activities['intervals']->id)->value('formula_version'))
        ->toBe(ActivityDeriver::FORMULA_VERSION)
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $this->activities['treadmill']->id)->value('computed_at'))
        ->toEqual($before);
});

it('derives named activities by our id or the Strava id', function () {
    $run = $this->activities['flat_run'];
    $gym = $this->activities['gym'];

    [$code, $out] = deriveRun(['user' => $this->user->id, '--activity' => "{$run->id},{$gym->strava_id}"]);

    expect($code)->toBe(0)->and($out['activities'])->toBe(2)
        ->and(ActivityMetric::forUser($this->user)->pluck('activity_id')->sort()->values()->all())
        ->toBe(collect([$run->id, $gym->id])->sort()->values()->all());

    // Named and already derived: recomputed unless --only-missing says otherwise.
    expect(deriveRun(['user' => $this->user->id, '--activity' => (string) $run->id])[1]['activities'])->toBe(1)
        ->and(deriveRun(['user' => $this->user->id, '--activity' => (string) $run->id, '--only-missing' => true])[1]['activities'])->toBe(0);
});

it('refuses unknown activities, other users\' activities and contradictory options', function () {
    $other = User::factory()->create();
    $foreign = Activity::factory()->for($other)->create();

    expect(Artisan::call('mp:derive', ['user' => $this->user->id, '--activity' => '999999']))->toBe(1)
        ->and(Artisan::call('mp:derive', ['user' => $this->user->id, '--activity' => (string) $foreign->id]))->toBe(1)
        ->and(Artisan::call('mp:derive', ['user' => $this->user->id, '--activity' => (string) $foreign->strava_id]))->toBe(1)
        ->and(Artisan::call('mp:derive', ['user' => $this->user->id, '--all' => true, '--only-missing' => true]))->toBe(1)
        ->and(Artisan::call('mp:derive', ['user' => 'nobody@example.test']))->toBe(1)
        ->and(ActivityMetric::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('leaves soft-deleted activities out of the derive and the daily load', function () {
    deriveRun(['user' => $this->user->id, '--all' => true]);
    $run = $this->activities['intervals'];
    $day = $run->local_date->format('Y-m-d');
    $run->delete();
    Activity::withTrashed()->forUser($this->user)->whereKey($run->id)->update(['derived_at' => null]);

    [, $out] = deriveRun(['user' => $this->user->id]);

    expect($out['activities'])->toBe(0)
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $run->id)->exists())->toBeTrue()
        ->and(DailyLoad::forUser($this->user)->where('local_date', $day)->first())
        ->load->toBe(0.0)
        ->activity_count->toBe(0);
});

it('counts an unreadable stream file as failed and derives the rest', function () {
    DeriveFixture::writeRaw($this->user, (int) $this->activities['intervals']->strava_id, 'not gzip at all');

    [$code, $out] = deriveRun(['user' => $this->user->id, '--all' => true]);

    expect($code)->toBe(1)
        ->and($out['failed'])->toBe(1)
        ->and($out['activities'])->toBe(15)
        ->and($out['failures'][0])->toBe(['activity_id' => $this->activities['intervals']->id, 'error' => 'ImportException'])
        ->and(Activity::forUser($this->user)->find($this->activities['intervals']->id)->derived_at)->toBeNull()
        ->and($out['daily_loads'])->toBe(32)
        ->and(DailyLoad::forUser($this->user)->where('local_date', $this->activities['intervals']->local_date->format('Y-m-d'))->first())
        ->unloaded_count->toBe(1);
});

it('keeps users apart', function () {
    $other = User::factory()->create();
    DeriveFixture::profile($other, DeriveFixture::profileJson('B'), '2026-01-01');
    $theirs = DeriveFixture::activity($other, $this->cases['flat_run'], '2026-03-10');
    deriveRun(['user' => $other->id, '--all' => true]);
    $theirMetrics = ActivityMetric::forUser($other)->firstOrFail()->toArray();
    $theirDays = DailyLoad::forUser($other)->count();

    deriveRun(['user' => $this->user->id, '--all' => true]);

    expect(ActivityMetric::forUser($other)->count())->toBe(1)
        ->and(ActivityMetric::forUser($other)->firstOrFail()->toArray())->toBe($theirMetrics)
        ->and(DailyLoad::forUser($other)->count())->toBe($theirDays)
        ->and(DailyLoad::forUser($this->user)->count())->toBe(32)
        ->and(ActivityMetric::forUser($this->user)->where('activity_id', $theirs->id)->exists())->toBeFalse()
        ->and(DB::table('activity_metrics')->where('activity_id', $theirs->id)->value('user_id'))->toBe($other->id);
});

it('judges an activity by the zone set valid on its date', function () {
    $later = DeriveFixture::profileJson('A');
    $later['hr']['zones'][0]['max'] = 120;
    $later['hr']['zones'][1]['min'] = 120;
    DeriveFixture::zoneSet($this->user, $later, '2026-03-10');

    $profiles = TrainingProfiles::for($this->user);
    expect($profiles->on('2026-03-09')->hrZones[0]->hi)->toBe(135.0)
        ->and($profiles->on('2026-03-10')->hrZones[0]->hi)->toBe(120.0)
        ->and($profiles->on('2025-12-31')->hrZones[0]->hi)->toBe(135.0)   // older than every set: the earliest
        ->and($profiles->on('2026-03-10')->hrZones[0]->index)->toBe(0)
        ->and($profiles->on('2026-03-10')->hrZones[4]->hi)->toBe(INF)
        ->and($profiles->on('2026-03-10')->paceZones[0]->slowSPerKm)->toBe(INF)
        ->and($profiles->on('2026-03-10')->paceZones[4]->fastSPerKm)->toBe(0.0)
        ->and($profiles->on('2026-03-10')->hrMax)->toBe(192.0)
        ->and(TrainingProfiles::for(User::factory()->create())->on('2026-03-10')->hrZones)->toBe([]);

    // flat_run (03-01) by the first set: the reference numbers; the same samples later shift zones.
    $copy = DeriveFixture::activity($this->user, $this->cases['flat_run'], '2026-03-20');
    deriveRun(['user' => $this->user->id, '--activity' => $this->activities['flat_run']->id.','.$copy->id]);
    $z1 = fn (Activity $a) => ActivityZoneTime::forUser($this->user)->where('activity_id', $a->id)
        ->where('model', 'hr')->where('zone_index', 0)->value('seconds');

    expect($z1($this->activities['flat_run']))->toBe(512.0)
        ->and($z1($copy))->toBeLessThan(512.0);
});
