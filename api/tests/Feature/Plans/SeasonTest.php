<?php

use App\Models\LifeEvent;
use App\Models\Race;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Sezona (GET /api/v1/plan/season) and the life events it shows (created, edited and deleted under /api/v1/plan/events):
| weeks from the plan's first to the goal race and past it, kinds, planned vs actual, counts
| (never a percentage), races with a prediction when predictable, the fitness projection as a
| described Tier C line; another user's rows never in it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->block = PlanFixture::block($this->user);
});

it('lays the season out week by week from the plan to the goal race, today first', function () {
    Race::factory()->for($this->user)->backyard()->create(['local_date' => '2026-06-26', 'priority' => 'C', 'name' => 'Synthetic Backyard']);
    LifeEvent::factory()->for($this->user)->create(['local_date' => '2026-06-19', 'end_date' => '2026-06-21', 'title' => 'Svadba', 'kind' => 'event']);
    LifeEvent::factory()->for(F::user())->create(['local_date' => '2026-06-19', 'title' => 'Not mine']);

    $res = $this->actingAs($this->user)->getJson('/api/v1/plan/season')->assertOk()->json();

    expect($res['window'])->toMatchArray(['start' => '2026-06-08', 'end' => '2026-06-28', 'end_reason' => 'goal_race', 'weeks' => 3])
        ->and($res['focus_index'])->toBe(1)
        ->and(collect($res['weeks'])->pluck('kind')->all())->toBe(['build', 'peak', 'taper'])
        ->and(collect($res['weeks'])->pluck('state')->all())->toBe(['past', 'current', 'future'])
        ->and($res['weeks'][0]['counts']['done'])->toBe(3)
        ->and($res['weeks'][0]['counts']['training'])->toBe(5)
        ->and($res['weeks'][0]['actual']['run_distance_m'])->toEqual(10100.0 + 12500.0 + 5000.0)
        ->and($res['weeks'][2]['actual'])->toBeNull()
        ->and($res['goal_race']['source'])->toBe('plan')
        ->and($res['goal_race']['days_until'])->toBe(11)
        ->and(collect($res['phases'])->pluck('kind')->all())->toBe(['build', 'peak', 'taper']);

    $races = collect($res['races'])->keyBy('name');
    expect($races['Synthetic Half']['is_goal'])->toBeTrue()
        ->and($races['Synthetic Half']['predictable'])->toBeTrue()
        ->and($races['Synthetic Half']['prediction'])->toBeArray()
        ->and($races['Synthetic Backyard']['predictable'])->toBeFalse()
        ->and($races['Synthetic Backyard']['prediction'])->toBeNull()
        ->and($res['weeks'][2]['race_ids'])->toHaveCount(2);

    expect($res['events'])->toHaveCount(1)
        ->and($res['events'][0]['title'])->toBe('Svadba')
        ->and($res['events'][0]['days'])->toBe(3)
        ->and($res['weeks'][1]['event_ids'])->toBe([$res['events'][0]['id']]);

    expect($res['projection']['tier'])->toBe('C')
        ->and($res['metrics']['projection']['tier'])->toBe('C');
});

it('goes past the goal race to a later season end, and without a plan follows the week start', function () {
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan/season?until=2026-07-20')->assertOk()->json();
    expect($res['window']['end_reason'])->toBe('query')
        ->and($res['window']['end'])->toBe('2026-07-26')
        ->and(end($res['weeks'])['in_plan'])->toBeFalse()
        ->and(end($res['weeks'])['counts'])->toBeNull()
        ->and($res['caveats'])->toContain('projection_ends_with_plan');

    $alone = F::user();
    freshGuards();
    $none = $this->actingAs($alone)->getJson('/api/v1/plan/season')->assertOk()->json();
    expect($none['plan'])->toBeNull()
        ->and($none['window']['start'])->toBe('2026-06-15')
        ->and($none['window']['end_reason'])->toBe('default')
        ->and($none['weeks'])->toHaveCount(13)
        ->and($none['projection'])->toBeNull();
});

it('creates, edits and deletes life events, once per client_id, field by field, 409 when stale', function () {
    $this->actingAs($this->user);
    $body = ['client_id' => 'ev-11111111', 'date' => '2026-07-03', 'end_date' => '2026-07-05', 'title' => 'Put u Novi Sad', 'kind' => 'travel'];
    $made = $this->postJson('/api/v1/plan/events', $body)->assertCreated()->json('event');
    $this->postJson('/api/v1/plan/events', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('event.id', $made['id']);

    $edit = $this->patchJson("/api/v1/plan/events/{$made['id']}", ['note' => 'Bez treninga.', 'version' => 1])->assertOk()->json('event');
    expect($edit['note'])->toBe('Bez treninga.')->and($edit['title'])->toBe('Put u Novi Sad')->and($edit['version'])->toBe(2);
    $this->patchJson("/api/v1/plan/events/{$made['id']}", ['title' => 'x', 'version' => 1])->assertStatus(409)->assertJsonPath('code', 'stale');
    $this->patchJson("/api/v1/plan/events/{$made['id']}", ['end_date' => '2026-07-01'])->assertStatus(422)->assertJsonPath('errors.end_date.0', 'before_start');
    $this->postJson('/api/v1/plan/events', ['date' => '2026-07-03', 'title' => 'x', 'kind' => 'party'])->assertStatus(422)->assertJsonPath('errors.kind.0', 'in');

    expect($this->getJson('/api/v1/plan/season?until=2026-07-20')->assertOk()->json('events'))->toHaveCount(1);
    $this->deleteJson("/api/v1/plan/events/{$made['id']}")->assertOk();
    expect(LifeEvent::query()->count())->toBe(0);
});

it('gives another user\'s life event a 404 that changes nothing', function () {
    $theirs = LifeEvent::factory()->for(F::user())->create(['local_date' => '2026-06-19', 'end_date' => null, 'title' => 'Theirs']);
    $this->actingAs($this->user);

    $this->patchJson("/api/v1/plan/events/{$theirs->id}", ['title' => 'Mine'])->assertNotFound();
    $this->deleteJson("/api/v1/plan/events/{$theirs->id}")->assertNotFound();
    expect($this->getJson('/api/v1/plan/season')->assertOk()->json('events'))->toBe([])
        ->and(DB::table('life_events')->where('id', $theirs->id)->value('title'))->toBe('Theirs');
});
