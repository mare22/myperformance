<?php

use App\Models\Activity;
use App\Models\PlanSession;
use App\Models\SyncRun;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| GET /api/v1/plan: plan against actual as counts and per-session ratios (never a percentage),
| unknown vs missed, a dash is not a zero, a ceiling never reads "under", the focus day, any week
| reachable, the goal race countdown, the projection (Tier C) and another user's plan unseen.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->block = PlanFixture::block($this->user);
});

function planSessionsById(array $week): array
{
    return collect($week['sessions'])->keyBy('id')->all();
}

it('matches every session of a finished week and counts them, training as the denominator', function () {
    $s = $this->block['s'];
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan?week=1')->assertOk()->json();
    $week = $res['week'];
    $by = planSessionsById($week);

    expect($week['week_index'])->toBe(1)
        ->and($week['state'])->toBe('past')
        ->and($week['purpose'])->toBe('Gradi obim.')
        ->and($by[$s['mon']->id]['status'])->toBe('done')
        ->and($by[$s['mon']->id]['basis'])->toBe('distance')
        ->and($by[$s['mon']->id]['ratio'])->toEqual(1.01)
        ->and($by[$s['mon']->id]['direction'])->toBe('on')
        ->and($by[$s['tue']->id]['status'])->toBe('missed')
        ->and($by[$s['wed']->id]['status'])->toBe('honoured')
        ->and($by[$s['thu']->id]['status'])->toBe('moved')
        ->and($by[$s['thu']->id]['day_offset'])->toBe(1)
        ->and($by[$s['thu']->id]['links'][0]['method'])->toBe('flex')
        ->and($by[$s['sun']->id]['status'])->toBe('skipped')
        ->and($by[$s['sun']->id]['skip_reason'])->toBe('illness');

    // six rows, one prescribed rest: five training sessions; moved counts as done too
    expect($week['counts']['planned'])->toBe(6)
        ->and($week['counts']['training'])->toBe(5)
        ->and($week['counts']['done'])->toBe(3)
        ->and($week['counts']['moved'])->toBe(1)
        ->and($week['counts']['missed'])->toBe(1)
        ->and($week['counts']['skipped'])->toBe(1)
        ->and($week['counts']['honoured'])->toBe(1)
        ->and($week['counts']['avg_shift_days'])->toEqual(1.0);
});

it('never reads a ceiling as under, and keeps the 2 % tolerance at its edge', function () {
    $s = $this->block['s'];
    $by = planSessionsById($this->actingAs($this->user)->getJson('/api/v1/plan?week=1')->json('week'));
    // 5 km under an 8 km ceiling: within, no ratio
    expect($by[$s['sat']->id]['direction'])->toBe('within')
        ->and($by[$s['sat']->id]['ratio'])->toBeNull()
        ->and($by[$s['sat']->id]['range_note'])->toBeNull();

    // 8.1 km on the same ceiling: still within (GPS noise), 8.3 km: over, above the ceiling
    Activity::query()->where('local_date', '2026-06-13')->update(['distance_m' => 8100.0]);
    $by = planSessionsById($this->getJson('/api/v1/plan?week=1')->json('week'));
    expect($by[$s['sat']->id]['direction'])->toBe('within');
    Activity::query()->where('local_date', '2026-06-13')->update(['distance_m' => 8300.0]);
    $by = planSessionsById($this->getJson('/api/v1/plan?week=1')->json('week'));
    expect($by[$s['sat']->id]['direction'])->toBe('over')
        ->and($by[$s['sat']->id]['range_note'])->toBe('above_ceiling');
});

it('says unknown, not missed, while nothing has synced since the session\'s day', function () {
    $s = $this->block['s'];
    // the watch last synced an activity on Monday 8 June: Tuesday's key session cannot be called missed
    $this->actingAs($this->user);
    Activity::query()->where('local_date', '>', '2026-06-08')->delete();
    $by = planSessionsById($this->getJson('/api/v1/plan?week=1')->json('week'));

    expect($by[$s['tue']->id]['status'])->toBe('unknown')
        ->and($by[$s['mon']->id]['status'])->toBe('done');

    // and stale data (no sync for days) keeps every unmatched past session unknown
    Activity::factory()->for($this->user)->on('2026-06-16')->create(['sport_type' => 'Run', 'distance_m' => 5000.0, 'moving_time_s' => 1800]);
    SyncRun::query()->update(['finished_at' => now()->subDays(3)]);
    $res = $this->getJson('/api/v1/plan?week=1')->json();
    expect(planSessionsById($res['week'])[$s['tue']->id]['status'])->toBe('unknown')
        ->and($res['caveats'])->toContain('freshness_stale');
});

it('keeps a dash load out of the sums as a floor, never a zero', function () {
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan')->assertOk()->json();
    $week = $res['week'];
    $monday = collect($week['days'])->firstWhere('date', '2026-06-15');
    $thursday = collect($week['days'])->firstWhere('date', '2026-06-18');

    expect($week['week_index'])->toBe(2)
        ->and($monday['planned_load'])->toBeNull()
        ->and($monday['planned_load_partial'])->toBeTrue()
        ->and($thursday['planned_distance_max_m'])->toBeNull()
        ->and($thursday['planned_distance_partial'])->toBeFalse() // a gym session has no distance by nature
        ->and($week['planned']['load_partial'])->toBeTrue()
        ->and($week['planned']['load'])->toEqual(60.0 + 60.0 + 110.0); // tue2, wed2, sat2; the dashes are left out
});

it('opens on today: the focus, today in full, the next session and the goal race countdown', function () {
    $s = $this->block['s'];
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan')->assertOk()->json();

    expect($res['focus'])->toMatchArray(['date' => F::TODAY, 'week_index' => 2, 'reason' => 'today', 'days_until' => 0])
        ->and($res['today_block']['is_today'])->toBeTrue()
        ->and(collect($res['today_block']['sessions'])->pluck('id')->all())->toBe([$s['wed2']->id])
        ->and($res['today_block']['sessions'][0]['status'])->toBe('pending')
        ->and($res['today_block']['sessions'][0]['editable']['move'])->toBeTrue()
        ->and($res['next_session']['id'])->toBe($s['thu2']->id)
        ->and($res['goal_race']['days_until'])->toBe(11)
        ->and($res['goal_race']['week_index'])->toBe(3)
        ->and($res['plan']['source'])->toBe('app');

    $tue = planSessionsById($res['week'])[$s['tue2']->id];
    expect($tue['status'])->toBe('pending')->and($tue['open'])->toBeTrue()
        ->and($res['week']['counts']['training_open'])->toBe(1)
        ->and($res['week']['ratio_suppressed_reason'])->toBe('week_not_over_sessions_ahead')
        ->and($res['week']['load_target']['position'])->toBeNull();
});

it('reaches any week, by index, by date or the next one, and names what it cannot read', function () {
    $this->actingAs($this->user);
    expect($this->getJson('/api/v1/plan?week=3')->json('week.week_index'))->toBe(3)
        ->and($this->getJson('/api/v1/plan?date=2026-06-09')->json('week.week_index'))->toBe(1)
        ->and($this->getJson('/api/v1/plan?week=next')->json('week.week_index'))->toBe(3);
    $bad = $this->getJson('/api/v1/plan?week=99')->assertOk()->json();
    expect($bad['week']['week_index'])->toBe(2)->and($bad['filters']['unreadable'])->toBe(['week']);

    $weeks = $this->getJson('/api/v1/plan')->json('weeks');
    expect(collect($weeks)->pluck('state')->all())->toBe(['past', 'current', 'future'])
        ->and($weeks[2]['actual'])->toBeNull()
        ->and($weeks[0]['actual']['activities'])->toBe(3)
        ->and($weeks[0]['load_target']['position'])->toBe('below');
});

it('reports counts and ratios and nowhere an adherence percentage', function () {
    $json = $this->actingAs($this->user)->getJson('/api/v1/plan')->assertOk()->getContent();
    $flat = array_keys(Arr::dot(json_decode($json, true)));
    // the one sentence that says why there is none is the only key that may name it
    $percent = array_filter($flat, fn ($k) => preg_match('/(adherence|compliance|percent|pct)(\.|$)/', $k) && $k !== 'basis.adherence');

    expect($percent)->toBe([])
        ->and(json_decode($json, true)['basis']['adherence'])->toContain('no single adherence score');
});

it('projects fitness over the plan\'s loads as a Tier C line that stops at a dash', function () {
    $p = $this->actingAs($this->user)->getJson('/api/v1/plan')->json('projection');

    expect($p['tier'])->toBe('C')
        ->and($p['available'])->toBeTrue()
        ->and($p['anchor_date'])->toBe('2026-06-16')
        // Thursday's gym session gives no load: the line stops there instead of inventing one
        ->and($p['stops_at'])->toBe('2026-06-18')
        ->and($p['stops_reason'])->toBe('load_not_given')
        ->and(collect($p['days'])->pluck('date')->all())->toBe(['2026-06-17']);
});

it('says where a plan from a plan file came from, as provenance only', function () {
    $this->block['plan']->update(['source_md' => "# Synthetic\n"]);
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan')->json();

    expect($res['plan']['source'])->toBe('file');
});

it('never shows another user\'s plan, sessions or activities', function () {
    $other = F::user();
    $theirs = PlanFixture::block($other);
    freshGuards();
    $res = $this->actingAs($other)->getJson('/api/v1/plan')->assertOk()->json();
    expect($res['plan']['id'])->toBe($theirs['plan']->id);

    freshGuards();
    $mine = $this->actingAs($this->user)->getJson('/api/v1/plan?plan='.$theirs['plan']->id)->assertOk()->json();
    expect($mine['plan']['id'])->toBe($this->block['plan']->id)
        ->and($mine['filters']['unreadable'])->toBe(['plan'])
        ->and(collect($mine['plans'])->pluck('id')->all())->toBe([$this->block['plan']->id])
        ->and(collect($mine['week']['sessions'])->pluck('id')->intersect(PlanSession::withoutGlobalScopes()->where('user_id', $other->id)->pluck('id')))->toBeEmpty();
});

it('answers with no plan and a reason when there is none', function () {
    $empty = F::user();
    freshGuards();
    $res = $this->actingAs($empty)->getJson('/api/v1/plan')->assertOk()->json();
    expect($res['plan'])->toBeNull()->and($res['not_found_reason'])->toBe('no_plans')->and($res['weeks'])->toBe([]);
    expect(TrainingPlan::query()->count())->toBe(0);
});
