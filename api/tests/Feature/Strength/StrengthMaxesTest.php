<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The max cards: a one-rep max only from a single on file (a
| tested max or a logged one-rep working set; the heaviest weight wins, a test over a logged
| single at the same weight), with its percentage table 40-100 %; without a single the heaviest
| set, labelled not a max, and no table. Never an estimate. Warm-ups and bodyweight sets never
| enter a card. And the exercise history: rows of the actual sets, the heaviest-set series.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

function logLift(string $date, string $slug, array $sets): array
{
    return test()->postJson('/api/v1/strength/sessions', ['local_date' => $date, 'exercises' => [['exercise' => $slug, 'sets' => $sets]]])
        ->assertCreated()->json();
}

it('shows the heaviest set, labelled not a one-rep max, with no table when no single is on file', function () {
    logLift('2026-06-01', 'Barbell_Bench_Press_-_Medium_Grip', [['reps' => 5, 'weight_kg' => 65], ['reps' => 5, 'weight_kg' => 70]]);
    logLift('2026-06-08', 'Barbell_Bench_Press_-_Medium_Grip', [['reps' => 1, 'weight_kg' => 90, 'kind' => 'warmup'], ['reps' => 3, 'weight_kg' => 72.5]]);

    $card = collect($this->getJson('/api/v1/strength/maxes')->assertOk()->json('cards'))->firstWhere('exercise_id', 'Barbell_Bench_Press_-_Medium_Grip');
    expect($card['one_rm'])->toBeNull()                         // a warm-up single is no max
        ->and($card['percentages'])->toBe([])
        ->and($card['heavy'])->toBeNull()
        ->and($card['heaviest'])->toMatchArray(['weight_kg' => 72.5, 'reps' => 3, 'local_date' => '2026-06-08'])
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['no_single']);
});

it('reads the one-rep max from a single on file and prints 40-100 % rounded to 2,5 kg', function () {
    logLift('2026-06-01', 'Back_Squat', [['reps' => 5, 'weight_kg' => 100], ['reps' => 1, 'weight_kg' => 115]]);
    $this->postJson('/api/v1/strength/maxes', ['exercise' => 'Back_Squat', 'local_date' => '2026-06-05', 'weight_kg' => 120, 'note' => 'test dan'])->assertCreated();

    $p = $this->getJson('/api/v1/strength/maxes')->assertOk();
    $card = collect($p->json('cards'))->firstWhere('exercise_id', 'Back_Squat');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 120, 'reps' => 1, 'source' => 'tested', 'local_date' => '2026-06-05'])
        ->and($card['heaviest_differs'])->toBeFalse()
        ->and(array_column($card['percentages'], 'pct'))->toBe(range(40, 100, 5))
        ->and($card['percentages'][0])->toMatchArray(['pct' => 40, 'kg' => 47.5, 'exact_kg' => 48.0, 'heavy' => false])
        ->and($card['percentages'][12])->toMatchArray(['pct' => 100, 'kg' => 120, 'heavy' => true])
        ->and($card['percentages'][8]['plates'])->toEqual([25, 10, 2.5])   // 80 %: 96 -> 95 kg = 20 + 2 x 37,5
        ->and($card['heavy']['threshold_kg'])->toEqual(96.0)
        ->and($card['heavy']['last']['local_date'])->toBe('2026-06-05')
        ->and($card['caveats'])->toBe([]);
    expect($p->json('percent_steps'))->toBe(range(40, 100, 5))->and($p->json('key_lifts.0'))->toBe('Back_Squat');

    // a logged single heavier than the test wins (the heaviest weight, not the source)
    logLift('2026-06-12', 'Back_Squat', [['reps' => 1, 'weight_kg' => 122.5]]);
    $card = collect($this->getJson('/api/v1/strength/maxes')->json('cards'))->firstWhere('exercise_id', 'Back_Squat');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 122.5, 'source' => 'logged'])
        ->and($card['latest_test_differs'])->toBeTrue()
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['logged_single']);
});

it('prefers a test over a logged single at the same weight and warns when a heavier set exists', function () {
    logLift('2026-06-01', 'Barbell_Deadlift', [['reps' => 1, 'weight_kg' => 140]]);
    $this->postJson('/api/v1/strength/maxes', ['exercise' => 'Barbell_Deadlift', 'local_date' => '2026-05-20', 'weight_kg' => 140])->assertCreated();
    logLift('2026-06-10', 'Barbell_Deadlift', [['reps' => 2, 'weight_kg' => 145]]);

    $card = collect($this->getJson('/api/v1/strength/maxes')->json('cards'))->firstWhere('exercise_id', 'Barbell_Deadlift');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 140, 'source' => 'tested'])
        ->and($card['one_rm_dates'])->toBe(['tested' => ['2026-05-20'], 'logged' => ['2026-06-01']])
        ->and($card['heaviest'])->toMatchArray(['weight_kg' => 145, 'reps' => 2])
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['heavier_set']);
});

it('keeps bodyweight sets (null kg) off the cards and shows a card for any exercise with a tested max', function () {
    logLift('2026-06-01', 'Pullups', [['reps' => 8], ['reps' => 8]]);
    $none = $this->getJson('/api/v1/strength/maxes')->json();
    expect($none['cards'])->toBe([])->and(collect($none['caveats'])->pluck('code'))->toContain('no_cards');

    $this->postJson('/api/v1/strength/maxes', ['exercise' => 'Goblet_Squat', 'local_date' => '2026-06-02', 'weight_kg' => 40])->assertCreated();
    $cards = $this->getJson('/api/v1/strength/maxes')->json('cards');
    expect(collect($cards)->pluck('exercise_id')->all())->toBe(['Goblet_Squat'])
        ->and($cards[0]['key_lift'])->toBeFalse()
        ->and($cards[0]['percentages'][0]['plates'])->toBeNull();   // not a barbell
});

it('writes a tested max idempotently, edits it with a version and refuses one in the future', function () {
    $body = ['client_id' => F::uuid(), 'exercise' => 'Back_Squat', 'local_date' => '2026-06-10', 'weight_kg' => 110];
    $m = $this->postJson('/api/v1/strength/maxes', $body)->assertCreated();
    $this->postJson('/api/v1/strength/maxes', $body)->assertOk()->assertJsonPath('max.id', $m->json('max.id'));
    $m->assertJsonPath('max.tested', true)->assertJsonPath('max.reps', 1)->assertJsonPath('card.one_rm.weight_kg', 110);
    $id = $m->json('max.id');
    $this->patchJson("/api/v1/strength/maxes/{$id}", ['weight_kg' => 112.5, 'version' => 1])->assertOk()->assertJsonPath('max.version', 2);
    $this->patchJson("/api/v1/strength/maxes/{$id}", ['weight_kg' => 100, 'version' => 1])->assertStatus(409);
    $this->postJson('/api/v1/strength/maxes', ['exercise' => 'Back_Squat', 'local_date' => '2026-06-20', 'weight_kg' => 100])
        ->assertUnprocessable()->assertJsonPath('errors.local_date.0', 'future');
    $this->postJson('/api/v1/strength/maxes', ['exercise' => 'Back_Squat', 'local_date' => '2026-06-10', 'weight_kg' => 0])
        ->assertUnprocessable()->assertJsonPath('errors.weight_kg.0', 'positive');
    $this->deleteJson("/api/v1/strength/maxes/{$id}")->assertNoContent();
});

it('draws an exercise\'s history as rows of actual sets and a heaviest-set series', function () {
    logLift('2026-05-25', 'Back_Squat', [['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 90], ['reps' => 5, 'weight_kg' => 90]]);
    logLift('2026-06-01', 'Back_Squat', [['reps' => 3, 'weight_kg' => 95], ['reps' => 3, 'weight_kg' => 95], ['reps' => 3, 'weight_kg' => 95]]);
    $last = logLift('2026-06-08', 'Back_Squat', [['reps' => 8, 'weight_kg' => 80], ['reps' => 1, 'weight_kg' => 105]]);
    $book = $last['exercises'][0]['user_exercise_id'];

    $h = $this->getJson("/api/v1/strength/exercises/{$book}?limit=2")->assertOk();
    expect($h->json('sessions'))->toHaveCount(2)
        ->and($h->json('has_more'))->toBeTrue()
        ->and($h->json('sessions.0.local_date'))->toBe('2026-06-08')
        ->and($h->json('sessions.1.groups.0'))->toMatchArray(['count' => 3, 'reps' => 3, 'weight_kg' => 95])
        ->and($h->json('plot.unit'))->toBe('kg')
        ->and($h->json('plot.one_rm_kg'))->toEqual(105)
        ->and(array_column($h->json('series.top'), 'value'))->toEqual([90, 95, 105])
        ->and(array_column($h->json('series.reps'), 'value'))->toBe([10, 9, 9])
        ->and($h->json('series.volume.0.value'))->toEqual(200 + 900)
        ->and($h->json('sessions.0.pct_of_max'))->toBe(100)
        ->and($h->json('card.one_rm.weight_kg'))->toEqual(105);
    $records = collect($h->json('records'))->keyBy('reps');
    expect($records[1]['weight_kg'])->toEqual(105)->and($records[3]['weight_kg'])->toEqual(95)->and($records[5]['weight_kg'])->toEqual(90);
    expect($this->getJson("/api/v1/strength/exercises/{$book}?offset=2&limit=2")->json('sessions.0.local_date'))->toBe('2026-05-25');
});
