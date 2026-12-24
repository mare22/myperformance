<?php

use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\StrengthSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The gym week by week (WeeksPayload, what the coach's strength tool answers): sessions per week
| (the watch's gym activities plus sessions logged without one, a linked pair once), sets per
| muscle fractional (primary 1, secondary 0.5, warm-ups never), and missing is not zero: a week
| with no record is null, a week whose sessions have no sets written has null sets and null
| muscle cells, a week with costed sessions has real zeros. And the strength block of a gym
| activity.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

/** The weeks payload as its reader receives it. */
function gymWeeks(array $query): array
{
    return F::wire(WeeksPayload::build(Context::for(test()->user), $query));
}

it('counts sessions and fractional sets per muscle per week, with nulls where nothing is known', function () {
    $gym = F::gym($this->user, '2026-06-01');                   // week of 1 June: a watch-only session
    F::gym($this->user, '2026-06-08');                          // week of 8 June: its sets are written
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-08', 'exercises' => [
        ['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 80], ['reps' => 5, 'weight_kg' => 80]]],
        ['exercise' => 'Pullups', 'sets' => [['reps' => 8]]],
    ]])->assertCreated()->assertJsonPath('session.activity_id', fn ($id) => $id !== null);
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-10', 'exercises' => [   // a home session, no watch
        ['exercise' => 'Plank', 'sets' => [['seconds' => 60]]],
    ]])->assertCreated();

    $w = gymWeeks(['weeks' => '4']);
    $series = collect($w['series'])->keyBy('week');
    expect($w['week_keys'])->toBe(['2026-06-01', '2026-06-08', '2026-06-15'])     // clamped to the first record
        ->and(collect($w['caveats'])->pluck('code'))->toContain('clamped', 'watch_only')
        ->and($series['2026-06-01'])->toMatchArray(['sessions' => 1, 'sets' => null, 'watch_only' => 1, 'no_record' => false])
        ->and($series['2026-06-08'])->toMatchArray(['sessions' => 2, 'sets' => 5, 'sessions_with_sets' => 2, 'tonnage_kg' => 1000.0, 'minutes' => 60])
        ->and($series['2026-06-15'])->toMatchArray(['sessions' => null, 'no_record' => true, 'partial' => true]);
    $rows = collect($w['coverage'])->keyBy('muscle');
    expect($rows['quadriceps']['sets'])->toEqual([null, 2.0, null])
        ->and($rows['glutes']['sets'])->toEqual([null, 1.0, null])
        ->and($rows['lats']['sets'])->toEqual([null, 1.0, null])
        ->and($rows['biceps']['sets'])->toEqual([null, 0.5, null])
        ->and($rows['chest']['sets'])->toEqual([null, 0.0, null])            // costed week: a real zero
        ->and($rows['quadriceps']['states'])->toBe(['none', 'held', 'none'])
        ->and($w['untouched'])->toContain('chest');
    expect(StrengthSession::query()->whereNotNull('activity_id')->count())->toBe(1);
});

it('answers a gym activity with its strength block, empty or logged', function () {
    $gym = F::gym($this->user, '2026-06-15');
    $empty = $this->getJson("/api/v1/strength/activities/{$gym->id}")->assertOk();
    $empty->assertJsonPath('is_gym', true)->assertJsonPath('session', null)->assertJsonPath('can_log', true)
        ->assertJsonPath('activity.moving_time_s', 3600);

    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'exercises' => [['exercise' => 'Plank', 'sets' => [['seconds' => 30]]]]])->assertCreated();
    $full = $this->getJson("/api/v1/strength/activities/{$gym->id}")->assertOk();
    $full->assertJsonPath('can_log', false)->assertJsonPath('session.exercises.0.name', 'Plank');

    $run = Activity::factory()->for($this->user)->on('2026-06-15')->create(['sport_type' => 'Run']);
    $this->getJson("/api/v1/strength/activities/{$run->id}")->assertOk()->assertJsonPath('is_gym', false)->assertJsonPath('can_log', false);
});

it('shows the previous session of the same movement beside each exercise', function () {
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-01', 'exercises' => [['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 75]]]]])->assertCreated();
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-08', 'exercises' => [['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 80]]]]])->assertCreated();
    $now = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [
        ['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 82.5]]],
        ['exercise' => 'Plank', 'sets' => [['seconds' => 40]]],
    ]])->assertCreated();
    expect($now->json('exercises.0.previous.local_date'))->toBe('2026-06-08')
        ->and($now->json('exercises.0.previous.sets.0.weight_kg'))->toEqual(80)
        ->and($now->json('exercises.1.previous'))->toBeNull();
});

it('counts a manual session left without a set nowhere, and counts it once a set is logged', function () {
    // picked on /snaga/novi, then left: an exercise and no set
    $left = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-10', 'exercises' => [['exercise' => 'Back_Squat']]])
        ->assertCreated();
    // a session with a note but no set stays: the user wrote something about that day
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-03', 'note' => 'mobilnost'])->assertCreated();

    $w = gymWeeks(['weeks' => '4']);
    $series = collect($w['series'])->keyBy('week');
    expect($w['week_keys'])->toBe(['2026-06-01', '2026-06-08', '2026-06-15'])
        ->and($series['2026-06-01'])->toMatchArray(['sessions' => 1, 'sets' => null, 'no_record' => false])
        ->and($series['2026-06-08'])->toMatchArray(['sessions' => null, 'sets' => null, 'no_record' => true])
        ->and($w['totals']['sessions'])->toBe(1);
    $list = $this->getJson('/api/v1/strength/sessions')->assertOk();
    expect($list->json('total'))->toBe(1)
        ->and(collect($list->json('sessions'))->pluck('local_date')->all())->toBe(['2026-06-03'])
        ->and($list->json('counts.parsed'))->toBe(1);
    expect(MaxesPayload::build(Context::for($this->user))['cards'])->toBe([]);

    // the session itself still answers: the logger can come back to it
    $id = $left->json('session.id');
    $line = $this->getJson("/api/v1/strength/sessions/{$id}")->assertOk()->json('exercises.0.id');
    $this->postJson("/api/v1/strength/session-exercises/{$line}/sets", ['reps' => 5, 'weight_kg' => 80])->assertCreated();

    expect(collect(gymWeeks(['weeks' => '4'])['series'])->keyBy('week')['2026-06-08'])->toMatchArray(['sessions' => 1, 'sets' => 1, 'no_record' => false])
        ->and($this->getJson('/api/v1/strength/sessions')->json('total'))->toBe(2);
});
