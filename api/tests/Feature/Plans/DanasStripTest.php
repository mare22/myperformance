<?php

use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Danas's week strip (GET /training/today, week_strip) carries the plan screen's own statuses:
| the whole plan is matched once with PlanMatcher, as GET /plan matches it, so a session skipped
| by hand, one done a day later by flex, or one whose flex window is still open never reads as
| missed on Danas while Plan says otherwise. And a session moved by hand into another week
| leaves a trace in the week it left (week.moved_out, the strip day's moved_out).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = F::user();
});

/** @return array<string, array<string, mixed>> planned sessions of the strip by id */
function stripPlanned(array $strip): array
{
    $out = [];
    foreach ($strip['days'] as $day) {
        foreach ($day['planned'] as $p) {
            $out[$p['id']] = $p + ['day' => $day['date']];
        }
    }

    return $out;
}

it('says skipped and moved on Danas exactly as the plan does, never missed', function () {
    // Saturday of week 1: Monday done, Tuesday's key run missed (no flex), Thursday's run done on
    // Friday by flex, and Sunday's long run skipped ahead of time by hand
    $this->travelTo(CarbonImmutable::parse('2026-06-13 08:00:00', 'UTC'));
    $block = PlanFixture::block($this->user);
    $s = $block['s'];
    $s['thu']->update(['skip_reason' => null]);
    $s['sat']->update(['skip_reason' => 'travel']); // skipped by hand (Plan: Preskoči)

    $this->actingAs($this->user);
    $plan = collect($this->getJson('/api/v1/plan?week=1')->assertOk()->json('week.sessions'))->keyBy('id');
    $strip = $this->getJson('/api/v1/training/today')->assertOk()->json('week_strip');
    $danas = stripPlanned($strip);

    expect($strip['matched'])->toBeTrue();
    foreach ([$s['mon'], $s['tue'], $s['thu'], $s['sat'], $s['sun']] as $session) {
        expect($danas[$session->id]['status'])->toBe($plan[$session->id]['status'])
            ->and($danas[$session->id]['day_offset'])->toBe($plan[$session->id]['day_offset']);
    }
    expect($danas[$s['thu']->id]['status'])->toBe('moved')
        ->and($danas[$s['thu']->id]['day_offset'])->toBe(1)
        ->and($danas[$s['sat']->id]['status'])->toBe('skipped')
        ->and($danas[$s['sun']->id]['status'])->toBe('skipped'); // illness, from the fixture

    // Friday's run is Thursday's session's, not an extra
    $friday = collect($strip['days'])->firstWhere('date', '2026-06-12');
    expect($friday['activities'][0]['session_id'])->toBe($s['thu']->id)
        ->and(collect($strip['days'])->firstWhere('date', '2026-06-11')['statuses'])->toBe(['moved']);
    // the one missed session is the key run Plan calls missed too
    expect(collect($danas)->where('status', 'missed')->keys()->all())->toBe([$s['tue']->id]);
});

it('keeps a past session whose flex window is open as pending (open), and an extra activity outside the plan', function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $s = PlanFixture::block($this->user)['s'];

    $strip = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('week_strip');
    $tue = stripPlanned($strip)[$s['tue2']->id];

    // yesterday, nothing on foot, a ride synced after it: its flex window is open, so not missed
    expect($tue['status'])->toBe('pending')
        ->and($tue['open'])->toBeTrue()
        ->and($tue['window_closes'])->toBe('2026-06-18')
        ->and(collect($strip['days'])->firstWhere('date', '2026-06-16')['activities'][0]['session_id'])->toBeNull();
});

it('leaves a trace in the week a session was moved out of, by hand, into another', function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $s = PlanFixture::block($this->user)['s'];
    $this->actingAs($this->user)->patchJson("/api/v1/plan/sessions/{$s['sat2']->id}", ['date' => '2026-06-23'])->assertOk();
    expect(PlanSession::forUser($this->user)->find($s['sat2']->id)->planned_date->format('Y-m-d'))->toBe('2026-06-20');

    $plan = $this->getJson('/api/v1/plan?week=2')->assertOk()->json();
    expect($plan['week']['moved_out'])->toHaveCount(1)
        ->and($plan['week']['moved_out'][0])->toMatchArray(['id' => $s['sat2']->id, 'planned_date' => '2026-06-20',
            'to_date' => '2026-06-23', 'to_week_index' => 3])
        ->and(collect($plan['weeks'])->firstWhere('week_index', 3)['moved_out'])->toBe([])
        ->and(collect($plan['week']['sessions'])->pluck('id'))->not->toContain($s['sat2']->id);

    $strip = $this->getJson('/api/v1/training/today')->json('week_strip');
    $saturday = collect($strip['days'])->firstWhere('date', '2026-06-20');
    expect($saturday['planned'])->toBe([])
        ->and($saturday['moved_out'][0])->toMatchArray(['id' => $s['sat2']->id, 'to_date' => '2026-06-23']);
});

it('matches nothing without a plan with weeks, and says so', function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $strip = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('week_strip');

    expect($strip['matched'])->toBeFalse()->and($strip['plan'])->toBeNull();
});

it('draws a run done on Monday by flex for last week\'s Sunday on both strips alike', function () {
    // Wednesday of week 2. Week 1's Sunday long run is not skipped this time, and Monday of week 2
    // plans nothing on foot, so Monday's run counts for Sunday's session (+1 by flex, across the week edge)
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $s = PlanFixture::block($this->user)['s'];
    $s['sun']->update(['skip_reason' => null]);
    $s['mon2']->delete();

    $this->actingAs($this->user);
    $week1 = collect($this->getJson('/api/v1/plan?week=1')->assertOk()->json('week.sessions'))->keyBy('id');
    expect($week1[$s['sun']->id])->toMatchArray(['status' => 'moved', 'day_offset' => 1]);

    $plan = $this->getJson('/api/v1/plan?week=2')->assertOk()->json('week');
    $monday = collect($plan['days'])->firstWhere('date', '2026-06-15');
    expect($monday['session_ids'])->toBe([])
        ->and($monday['actual_activities'])->toBe(1)
        ->and($monday['actual_distance_m'])->toEqual(7000.0)
        ->and($monday['unplanned'])->toBe([])
        ->and($monday['activities'])->toHaveCount(1)
        ->and($monday['activities'][0]['session_id'])->toBe($s['sun']->id)
        ->and($monday['activities'][0]['counted_for'])->toMatchArray(['session_id' => $s['sun']->id, 'date' => '2026-06-14', 'day_offset' => 1])
        // the week's actual sums count it too
        ->and($plan['actual']['run_distance_m'])->toEqual(7000.0);

    // Danas draws the same: the same activities with the same sessions, the same statuses, every day
    $strip = $this->getJson('/api/v1/training/today')->assertOk()->json('week_strip');
    $look = fn (array $acts) => collect($acts)->mapWithKeys(fn ($a) => [($a['activity_id'] ?? $a['id']) => $a['session_id']])->sortKeys()->all();
    foreach ($plan['days'] as $day) {
        $danas = collect($strip['days'])->firstWhere('date', $day['date']);
        expect($look($danas['activities']))->toBe($look($day['activities']), $day['date'])
            ->and($danas['statuses'])->toBe($day['statuses'], $day['date']);
    }
});

it('shows today a run done for yesterday\'s session of the week before', function () {
    // Monday of week 2, evening: Sunday's long run of week 1 was run today
    $this->travelTo(CarbonImmutable::parse('2026-06-15 17:00:00', 'UTC'));
    $s = PlanFixture::block($this->user)['s'];
    $s['sun']->update(['skip_reason' => null]);
    $s['mon2']->delete();

    $block = $this->actingAs($this->user)->getJson('/api/v1/plan')->assertOk()->json('today_block');
    expect($block['date'])->toBe('2026-06-15')
        ->and($block['sessions'])->toBe([])
        ->and($block['unplanned'])->toBe([])
        ->and($block['day']['actual_activities'])->toBe(1)
        ->and($block['day']['activities'][0]['counted_for'])->toMatchArray(['session_id' => $s['sun']->id, 'date' => '2026-06-14']);
});

it('puts on Danas the plan the plan screen shows when two plans meet in one week', function () {
    // the block is active and covers today; a second plan, upcoming, starts on Saturday of this week
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $a = PlanFixture::block($this->user);
    $b = TrainingPlan::factory()->for($this->user)->create(['title' => 'Synthetic next block', 'status' => 'upcoming',
        'start_date' => '2026-06-20', 'end_date' => '2026-07-03', 'race_id' => null, 'source_md' => null]);
    $bWeek = PlanWeek::factory()->for($b)->create(['week_index' => 1, 'start_date' => '2026-06-20', 'end_date' => '2026-06-26', 'kind' => 'build']);
    $bSession = PlanSession::factory()->for($bWeek, 'week')->create(['local_date' => '2026-06-20', 'seq' => 1, 'title' => 'Other plan']);

    $this->actingAs($this->user);
    $plan = $this->getJson('/api/v1/plan')->assertOk()->json();
    $strip = $this->getJson('/api/v1/training/today')->assertOk()->json('week_strip');

    expect($plan['plan']['id'])->toBe($a['plan']->id)
        ->and($strip['plan']['id'])->toBe($plan['plan']['id'])
        ->and(array_keys(stripPlanned($strip)))->not->toContain($bSession->id)
        ->and(array_keys(stripPlanned($strip)))->toContain($a['s']['sat2']->id);
});
