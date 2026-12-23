<?php

use App\Models\SessionRpe;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Training\TrainingFixture as F;

/*
| GET /api/v1/training/activities and /activities/calendar: the filter contract, sorting with
| missing figures last both ways, paging, not_applicable and derived on every row, extents, the
| month grid's four day states - and another user's rows never in any of it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('refuses a visitor and a user without two-factor on every training route; the one write corrects an indoor session', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with((string) $r->getName(), 'api.v1.training.'));
    expect($routes->count())->toBe(12);

    $a = F::run($this->user, '2026-06-01');
    $call = function ($r) use ($a) {
        $uri = '/'.str_replace('{activity}', (string) $a->id, $r->uri());

        return $r->getName() === 'api.v1.training.activities.update' ? $this->patchJson($uri, []) : $this->getJson($uri);
    };
    foreach ($routes as $r) {
        expect($r->methods())->toBe($r->getName() === 'api.v1.training.activities.update' ? ['PATCH'] : ['GET', 'HEAD']);
    }
    foreach ($routes as $r) {
        $call($r)->assertUnauthorized();
    }
    $this->actingAs(User::factory()->create(['temporary_password_expires_at' => now()->addDay()]));
    foreach ($routes as $r) {
        $call($r)->assertForbidden()->assertJson(['code' => 'password_change_required']);
    }
    freshGuards();
    $this->actingAs($this->user);
    foreach ($routes as $r) {
        // an outdoor run is not correctable: the write answers 422, every read 200
        $r->getName() === 'api.v1.training.activities.update' ? $call($r)->assertUnprocessable() : $call($r)->assertOk();
    }
});

it('lists the user\'s activities newest first with paging from the server', function () {
    foreach (['2026-06-01', '2026-06-05', '2026-06-10', '2026-06-12'] as $d) {
        F::run($this->user, $d);
    }
    F::gym($this->user, '2026-06-11');

    $page = $this->actingAs($this->user)->getJson('/api/v1/training/activities?limit=2')->assertOk()->json();

    expect($page['total'])->toBe(5)
        ->and($page['count'])->toBe(2)
        ->and($page['has_more'])->toBeTrue()
        ->and(array_column($page['activities'], 'local_date'))->toBe(['2026-06-12', '2026-06-11'])
        ->and($page['sort'])->toBe('date')
        ->and($page['filters']['sports'])->toBe(['*'])
        ->and($page['filters']['range'])->toBe('all')
        ->and($page['filters']['start'])->toBe('2026-06-01'); // clamped to the first activity

    $last = $this->getJson('/api/v1/training/activities?limit=2&offset=4')->assertOk()->json();
    expect($last['count'])->toBe(1)->and($last['has_more'])->toBeFalse();
});

it('stamps not_applicable and derived on every row, and keeps missing apart from does-not-apply', function () {
    F::run($this->user, '2026-06-10');
    $gym = F::gym($this->user, '2026-06-11');
    $tread = F::treadmill($this->user, '2026-06-12');
    F::run($this->user, '2026-06-13', ['derived_at' => null], null); // not derived yet

    $rows = collect($this->actingAs($this->user)->getJson('/api/v1/training/activities')->assertOk()->json('activities'))->keyBy('id');

    $g = $rows[$gym->id];
    expect($g['not_applicable'])->toBe(['distance', 'pace', 'gap', 'elevation', 'decoupling', 'span'])
        ->and($g['distance_m'])->toBeNull()
        ->and($g['pace_s_per_km'])->toBeNull()
        ->and($g['load'])->toEqual(45.0)
        ->and($g['derived'])->toBe(['metrics' => true, 'pending' => false]);

    // a treadmill's climb is missing (could exist, was not measured), not "does not apply"
    $t = $rows[$tread->id];
    expect($t['not_applicable'])->toBe([])
        ->and($t['elevation_gain_m'])->toBeNull()
        ->and($t['elevation_loss_m'])->toBeNull()   // descent on a treadmill is drift
        ->and($t['vam_m_per_h'])->toBeNull()
        ->and($t['pace_s_per_km'])->toEqual(300.0);

    $pending = $rows->first(fn ($r) => $r['local_date'] === '2026-06-13');
    expect($pending['derived'])->toBe(['metrics' => false, 'pending' => true])
        ->and($pending['load'])->toBeNull();
});

it('applies the filter contract: aliases, workout type 0 with null, ranges that missing never matches', function () {
    F::run($this->user, '2026-06-01', ['sport_type' => 'TrailRun', 'workout_type' => 0]);
    F::run($this->user, '2026-06-02', ['workout_type' => null, 'distance_m' => 21000.0, 'moving_time_s' => 6300]);
    F::run($this->user, '2026-06-03', ['workout_type' => 1, 'name' => 'Synthetic Race Žitorađa']);
    F::gym($this->user, '2026-06-04');
    F::run($this->user, '2026-06-05', ['sport_type' => 'Ride', 'distance_m' => 40000.0]);
    $this->actingAs($this->user);

    $ids = fn (string $q) => collect($this->getJson('/api/v1/training/activities?'.$q)->assertOk()->json('activities'))->pluck('local_date')->sort()->values()->all();

    expect($ids('sport=runs'))->toBe(['2026-06-01', '2026-06-02', '2026-06-03'])
        ->and($ids('sport=strength'))->toBe(['2026-06-04'])
        ->and($ids('sport=runs&workout_type=0'))->toBe(['2026-06-01', '2026-06-02'])
        ->and($ids('max_km=15'))->toBe(['2026-06-01', '2026-06-03']) // the gym session's missing distance is not small
        ->and($ids('min_km=15&sport=foot'))->toBe(['2026-06-02'])
        ->and($ids('q=zitoradja'))->toBe([])
        ->and($ids('q=zitorad'))->toBe(['2026-06-03']) // diacritics folded both sides
        ->and($ids('max_dcpl=50'))->toBe(['2026-06-01', '2026-06-02', '2026-06-03']) // decoupling exists on foot only
        ->and($ids('has_gps=0'))->toBe(['2026-06-04'])
        ->and($ids('range=7d'))->toBe([]);
});

it('filters by rating: a session RPE with a number, or Strava\'s perceived exertion', function () {
    $own = F::run($this->user, '2026-06-01');
    $noteOnly = F::run($this->user, '2026-06-02');
    $strava = F::run($this->user, '2026-06-03', ['perceived_exertion' => 6.0]);
    F::run($this->user, '2026-06-04');
    SessionRpe::factory()->for($own)->create(['rpe' => 5]);
    SessionRpe::factory()->for($noteOnly)->create(['rpe' => null, 'note' => 'only a note']);
    $this->actingAs($this->user);

    $rated = $this->getJson('/api/v1/training/activities?has_rpe=1')->assertOk()->json();
    expect(collect($rated['activities'])->pluck('id')->sort()->values()->all())->toBe([$own->id, $strava->id])
        ->and(collect($rated['activities'])->firstWhere('id', $own->id)['rpe'])->toBe(['value' => 5, 'source' => 'session'])
        ->and(collect($rated['activities'])->firstWhere('id', $strava->id)['rpe'])->toEqual(['value' => 6.0, 'source' => 'device']);
    expect($this->getJson('/api/v1/training/activities?has_rpe=false')->json('total'))->toBe(2)
        ->and($this->getJson('/api/v1/training/activities')->json('filters.extents.with_rpe'))->toBe(2);
});

it('drops and names an unreadable value instead of refusing, and names a sport that matches nothing', function () {
    F::run($this->user, '2026-06-01', ['sport_type' => 'TrailRun']);

    $res = $this->actingAs($this->user)
        ->getJson('/api/v1/training/activities?min_km=abc&has_gps=maybe&sort=bogus&dir=up&range=forever&sport=trailrun,Snowboard')
        ->assertOk()->json();

    expect($res['filters']['unreadable'])->toEqualCanonicalizing(['min_km', 'has_gps', 'range', 'sort', 'dir'])
        ->and($res['sort'])->toBe('date')
        ->and($res['filters']['unknown_sports'])->toBe([
            ['requested' => 'trailrun', 'did_you_mean' => 'TrailRun'],
            ['requested' => 'Snowboard', 'did_you_mean' => null],
        ])
        ->and($res['total'])->toBe(0);
});

it('names only the sports a query typed, never a member of an alias the user has none of', function () {
    F::run($this->user, '2026-06-01'); // a Run only: no TrailRun, no VirtualRun on file
    $this->actingAs($this->user);

    expect($this->getJson('/api/v1/training/activities')->assertOk()->json('filters.unknown_sports'))->toBe([])
        ->and($this->getJson('/api/v1/training/activities?sport=runs')->json('filters.unknown_sports'))->toBe([])
        ->and($this->getJson('/api/v1/training/stats/volume')->assertOk()->json('filters.unknown_sports'))->toBe([])
        ->and($this->getJson('/api/v1/training/activities?sport=runs,Swim')->json('filters.unknown_sports'))
        ->toBe([['requested' => 'Swim', 'did_you_mean' => null]]);
});

it('sorts a missing figure last in both directions', function () {
    F::run($this->user, '2026-06-01', ['distance_m' => 5000.0, 'moving_time_s' => 1500]);
    F::run($this->user, '2026-06-02', ['distance_m' => 15000.0, 'moving_time_s' => 4800]);
    F::gym($this->user, '2026-06-03');
    $this->actingAs($this->user);

    $order = fn (string $q) => collect($this->getJson('/api/v1/training/activities?'.$q)->assertOk()->json('activities'))->pluck('distance_m')->all();

    expect($order('sort=distance&dir=asc'))->toEqual([5000.0, 15000.0, null])
        ->and($order('sort=distance&dir=desc'))->toEqual([15000.0, 5000.0, null])
        ->and($order('sort=pace&dir=asc'))->toEqual([5000.0, 15000.0, null]); // 5:00/km before 5:20/km, gym has none
});

it('ships route shapes on a small page and says when a big page leaves them out', function () {
    $a = F::run($this->user, '2026-06-01');
    F::track($a);
    $this->actingAs($this->user);

    $small = $this->getJson('/api/v1/training/activities?limit=10')->assertOk()->json();
    expect($small['activities'][0]['shape'])->toBe([0, 1000, 1000, 1000, 1000, 0, 0, 0, 0, 1000])
        ->and($small['activities'][0]['has_shape'])->toBeTrue()
        ->and($small['activities'][0])->not->toHaveKey('track') // never coordinates in the feed
        ->and($small['shapes_omitted'])->toBeNull();

    $big = $this->getJson('/api/v1/training/activities?limit=100')->assertOk()->json();
    expect($big['activities'][0])->not->toHaveKey('shape')
        ->and($big['shapes_omitted']['reason'])->toBe('page_too_large')
        ->and($big['shapes_omitted']['count'])->toBe(1);
});

it('reports filter extents over the window and sport with the narrowings cleared', function () {
    F::run($this->user, '2026-06-01', ['distance_m' => 5000.0]);
    F::run($this->user, '2026-06-02', ['distance_m' => 21000.0]);
    F::gym($this->user, '2026-06-03');

    $ext = $this->actingAs($this->user)->getJson('/api/v1/training/activities?min_km=10')->assertOk()->json('filters.extents');

    expect($ext['of'])->toBe(3)
        ->and($ext['ranges']['km'])->toEqual(['min' => 5.0, 'max' => 21.0, 'missing' => 1])
        ->and($ext['ranges']['dcpl']['missing'])->toBe(1)
        ->and($ext['with_gps'])->toBe(2);
});

it('never shows another user\'s activities in the list, the extents or the sports on file', function () {
    $other = F::user();
    F::run($other, '2026-06-01', ['sport_type' => 'Swim', 'distance_m' => 2000.0]);
    F::run($other, '2026-06-02');
    $mine = F::run($this->user, '2026-06-03');

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/activities?sport=Swim')->assertOk()->json();
    expect($res['total'])->toBe(0)
        ->and($res['filters']['unknown_sports'])->toBe([['requested' => 'Swim', 'did_you_mean' => null]]);

    $all = $this->getJson('/api/v1/training/activities')->assertOk()->json();
    expect(collect($all['activities'])->pluck('id')->all())->toBe([$mine->id])
        ->and($all['filters']['extents']['of'])->toBe(1);
});

it('draws a month grid that follows the week start and keeps rest, future and before-data apart', function () {
    F::run($this->user, '2026-06-03', ['distance_m' => 8000.0]);
    F::gym($this->user, '2026-06-03');
    F::run($this->user, '2026-06-10', [], ['load' => null, 'load_source' => 'none']);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/activities/calendar?month=2026-06')->assertOk()->json();
    $days = collect($res['days'])->keyBy('date');

    expect($res['grid_start'])->toBe('2026-06-01') // a Monday
        ->and($res['grid_end'])->toBe('2026-07-05')
        ->and($days['2026-06-02']['state'])->toBe('before_data')
        ->and($days['2026-06-02']['sessions'])->toBeNull()
        ->and($days['2026-06-03']['state'])->toBe('active')
        ->and($days['2026-06-03']['sessions'])->toBe(2)
        ->and($days['2026-06-03']['distance_m'])->toEqual(8000.0)
        ->and($days['2026-06-03']['load'])->toEqual(105.0)
        ->and($days['2026-06-04']['state'])->toBe('rest')
        ->and($days['2026-06-04']['sessions'])->toBe(0)
        ->and($days['2026-06-04']['heat'])->toBe(0)
        ->and($days['2026-06-10']['load'])->toBeNull() // a session with no load: unknown, not 0
        ->and($days['2026-06-10']['heat'])->toBeNull()
        ->and($days['2026-06-18']['state'])->toBe('future')
        ->and($res['totals']['sessions'])->toBe(3)
        ->and($res['totals']['load_partial'])->toBeTrue();

    // a Sunday week start moves the grid
    $this->user->forceFill(['week_start' => 'sunday'])->save();
    expect($this->getJson('/api/v1/training/activities/calendar?month=2026-06')->json('grid_start'))->toBe('2026-05-31');
});

it('ignores another user\'s activities in the calendar and names an unreadable month', function () {
    $other = F::user();
    F::run($other, '2026-06-05');

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/activities/calendar?month=2026-13')->assertOk()->json();

    expect($res['month'])->toBe('2026-06')
        ->and($res['filters']['unreadable'])->toContain('month')
        ->and(collect($res['days'])->where('state', 'active')->count())->toBe(0)
        ->and($res['totals'])->toBeNull()
        ->and($res['totals_unavailable'])->toBe('before_first_activity');
});
