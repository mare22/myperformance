<?php

use App\Domain\Strength\Payloads\SessionListPayload;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\StrengthSession;
use App\Models\StrengthSet;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| A gym session's writes. Over HTTP: a sentence typed for a gym activity (stored verbatim,
| pending), client_id idempotency, the sentence rewritten while it waits, 409 on a stale version,
| on a sentence that has its sets and on a second session for one activity, and a standalone
| session tied to its activity. In the domain writer (the demo season and the fixtures write
| through it): a session made of its sets (nullable kilograms, per-side sets, warm-ups) with its
| sentence composed from them, and the link between a standalone session and the gym activity of
| its day.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

function setsSession(array $extra = []): array
{
    return [
        'client_id' => F::uuid(),
        'local_date' => '2026-06-15',
        'time' => '18:30',
        'exercises' => [
            ['exercise' => 'Back_Squat', 'sets' => [
                ['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'],
                ['reps' => 5, 'weight_kg' => 80],
                ['reps' => 5, 'weight_kg' => 80],
                ['reps' => 5, 'weight_kg' => 80],
            ]],
            ['exercise' => 'Pullups', 'sets' => [['reps' => 8], ['reps' => 8], ['reps' => 7]]],
            ['exercise' => 'Plank', 'sets' => [['seconds' => 60], ['seconds' => 60]]],
            ['exercise' => 'Bulgarian_Split_Squat', 'sets' => [['reps' => 8, 'weight_kg' => 20, 'per_side' => true]]],
            ['exercise' => 'Farmers_Walk', 'sets' => [['distance_m' => 40, 'weight_kg' => 48]]],
        ],
    ] + $extra;
}

/** The fields a write of the domain writer was refused for, by code. */
function refusedFields(Closure $write): ?array
{
    try {
        $write();
    } catch (StrengthError $e) {
        return $e->extra['errors'] ?? [];
    }

    return null;
}

it('has the strength routes the app calls and no other', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'api.v1.strength.'))
        ->map(fn ($route) => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri())->sort()->values()->all();

    expect($routes)->toBe([
        'DELETE api/v1/strength/sessions/{session}',
        'GET api/v1/strength/activities/{activity}',
        'GET api/v1/strength/exercises',
        'GET api/v1/strength/exercises/{exercise}/progress',
        'GET api/v1/strength/overview',
        'PATCH api/v1/strength/sessions/{session}',
        'POST api/v1/strength/sessions',
        'PUT api/v1/strength/muscles/pins',
        'PUT api/v1/strength/sessions/{session}/exercises',
    ]);
});

it('stores a sentence typed for a gym activity verbatim, as pending', function () {
    $gym = F::gym($this->user, '2026-06-16', '18:30');
    $text = "čučanj 5x5 80\nzgibovi 3x8";
    $r = $this->postJson('/api/v1/strength/sessions', ['client_id' => F::uuid(), 'activity_id' => $gym->id, 'sentence' => $text])->assertCreated();

    $r->assertJsonPath('session.status', 'pending')->assertJsonPath('session.source', 'app')
        ->assertJsonPath('session.sentence', $text)->assertJsonPath('session.editable', ['sentence' => true, 'exercises' => false])
        ->assertJsonPath('session.local_date', '2026-06-16')->assertJsonPath('session.time', '18:30')
        ->assertJsonPath('session.activity_id', $gym->id)->assertJsonPath('link.state', 'linked')
        ->assertJsonPath('activity.id', $gym->id)->assertJsonPath('activity.moving_time_s', 3600)
        ->assertJsonPath('exercises', [])->assertJsonPath('muscles', null)
        ->assertJsonPath('written', ['type' => 'session', 'id' => $r->json('session.id'), 'created' => true]);
    expect(collect($r->json('caveats'))->pluck('code'))->toContain('pending');

    // the activity's block shows it and offers no second one; the coach's list has it with no counts
    $this->getJson("/api/v1/strength/activities/{$gym->id}")->assertOk()
        ->assertJsonPath('session.session.sentence', $text)->assertJsonPath('can_log', false)->assertJsonPath('candidates', []);
    $list = F::wire(SessionListPayload::build(Context::for($this->user), ['status' => 'pending']));
    expect($list['sessions'])->toHaveCount(1)->and($list['sessions'][0]['sets'])->toBeNull()->and($list['counts']['pending'])->toBe(1);
});

it('takes a sentence for an activity, with nothing beside it', function () {
    $gym = F::gym($this->user, '2026-06-16');
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-16', 'sentence' => 'plank 3x60'])
        ->assertUnprocessable()->assertJsonPath('code', 'invalid')->assertJsonPath('errors.activity_id.0', 'required');
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id])
        ->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'required');
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => '   '])
        ->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'required');
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => str_repeat('a', 4001)])
        ->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'too_big');
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => 'plank', 'client_id' => 'not-a-uuid'])
        ->assertUnprocessable()->assertJsonPath('errors.client_id.0', 'uuid');
    expect(StrengthSession::query()->count())->toBe(0);

    // a time or a note sent beside the sentence is not written; sets beside it are a question of which one counts
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => 'plank 3x60', 'time' => '06:00', 'note' => 'x'])->assertCreated()
        ->assertJsonPath('session.status', 'pending')->assertJsonPath('session.time', '18:00')->assertJsonPath('session.note', null)
        ->assertJsonPath('exercises', [])->assertJsonPath('cards', []);
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => F::gym($this->user, '2026-06-15')->id, 'sentence' => 'plank 3x60',
        'exercises' => [['exercise' => 'Plank', 'count' => 'time', 'per_side' => false, 'sets' => [['seconds' => 60]]]]])
        ->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'sentence_or_exercises');
    expect(StrengthSet::query()->count())->toBe(0)->and(StrengthSession::query()->count())->toBe(1);
});

it('answers a repeated create with the session it made the first time', function () {
    $gym = F::gym($this->user, '2026-06-16');
    $body = ['client_id' => F::uuid(), 'activity_id' => $gym->id, 'sentence' => 'plank 3x60'];
    $first = $this->postJson('/api/v1/strength/sessions', $body)->assertCreated();
    $again = $this->postJson('/api/v1/strength/sessions', $body)->assertOk();

    expect($again->json('session.id'))->toBe($first->json('session.id'))
        ->and($again->json('written.created'))->toBeFalse()
        ->and(StrengthSession::query()->count())->toBe(1);
});

it('addresses a session by the client_id it was created with (the offline outbox)', function () {
    $gym = F::gym($this->user, '2026-06-16');
    $cid = F::uuid();
    $made = $this->postJson('/api/v1/strength/sessions', ['client_id' => $cid, 'activity_id' => $gym->id, 'sentence' => 'plank 3x60'])->assertCreated();

    $this->patchJson("/api/v1/strength/sessions/{$cid}", ['sentence' => 'plank 3x75'])->assertOk()
        ->assertJsonPath('session.id', $made->json('session.id'))->assertJsonPath('session.client_id', $cid)
        ->assertJsonPath('session.sentence', 'plank 3x75')->assertJsonPath('written.created', false);
    $this->patchJson('/api/v1/strength/sessions/'.F::uuid(), ['sentence' => 'x'])->assertNotFound();
});

it('rewrites a sentence while it waits, and refuses an older version with 409 and the row as it is now', function () {
    $gym = F::gym($this->user, '2026-06-16');
    $r = $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => 'čučanj 5x5 80'])->assertCreated();
    $sid = $r->json('session.id');
    expect($r->json('session.version'))->toBe(1);

    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['sentence' => 'čučanj 5x5 82,5', 'version' => 1])->assertOk()
        ->assertJsonPath('session.sentence', 'čučanj 5x5 82,5')->assertJsonPath('session.version', 2)->assertJsonPath('session.status', 'pending');
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['sentence' => 'čučanj 5x5 85', 'version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('version', 2)->assertJsonPath('current.sentence', 'čučanj 5x5 82,5');
    // the same words again change nothing, and an empty sentence is refused
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['sentence' => 'čučanj 5x5 82,5'])->assertOk()->assertJsonPath('session.version', 2);
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['sentence' => ''])->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'required');
    // a date, a time or a note are not a session's to edit
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['local_date' => '2026-06-01', 'time' => '06:00', 'note' => 'x'])->assertOk()
        ->assertJsonPath('session.local_date', '2026-06-16')->assertJsonPath('session.time', '18:00')->assertJsonPath('session.note', null)
        ->assertJsonPath('session.version', 2);

    // an imported sentence that waits is rewritten like any other, keeping its source
    $waiting = StrengthSession::factory()->for($this->user)->create(['source' => 'import', 'sentence' => 'synthetic 3x5']);
    $this->patchJson("/api/v1/strength/sessions/{$waiting->id}", ['sentence' => 'synthetic 3x6'])->assertOk()
        ->assertJsonPath('session.sentence', 'synthetic 3x6')->assertJsonPath('session.source', 'import');
});

it('keeps the sentence of a session that has its sets: 409 sentence_locked', function () {
    $parsed = StrengthSession::factory()->for($this->user)->parsed()->create(['source' => 'ai', 'sentence' => 'čučanj 3x5 80']);
    $ofSets = F::log($this->user, '2026-06-15', ['Plank' => [['seconds' => 45]]]);

    foreach ([$parsed, $ofSets] as $session) {
        expect(F::session($this->user, $session)['session']['editable'])->toBe(['sentence' => false, 'exercises' => true]);
        $this->patchJson("/api/v1/strength/sessions/{$session->id}", ['sentence' => 'x'])->assertStatus(409)->assertJsonPath('code', 'sentence_locked');
    }
    expect($parsed->refresh()->sentence)->toBe('čučanj 3x5 80')->and($ofSets->refresh()->sentence)->toBe('Plank: 1x45 s');
});

it('keeps one session per activity: a second one is 409 activity_taken', function () {
    $gym = F::gym($this->user, '2026-06-15');
    $first = F::log($this->user, '2026-06-15', ['Plank' => [['seconds' => 45]]], ['activity_id' => $gym->id]);
    $shown = F::session($this->user, $first);
    expect($shown['session'])->toMatchArray(['local_date' => '2026-06-15', 'time' => '18:00', 'activity_id' => $gym->id])
        ->and($shown['activity'])->toMatchArray(['id' => $gym->id, 'moving_time_s' => 3600])
        ->and($shown['link']['state'])->toBe('linked');

    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => 'plank'])
        ->assertStatus(409)->assertJsonPath('code', 'activity_taken')->assertJsonPath('session_id', $first->id);
    $other = F::write($this->user, ['local_date' => '2026-06-14', 'sentence' => 'plank']);
    $this->patchJson("/api/v1/strength/sessions/{$other->id}", ['activity_id' => $gym->id])
        ->assertStatus(409)->assertJsonPath('code', 'activity_taken');

    $run = Activity::factory()->for($this->user)->on('2026-06-15')->create(['sport_type' => 'Run']);
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $run->id, 'sentence' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'activity_not_gym');
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => 999999, 'sentence' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'not_found');
    expect(StrengthSession::query()->count())->toBe(2);
});

it('ties a standalone session to a gym activity, which gives it its day', function () {
    // two gym activities that day and no time to choose by: the session stays standalone and both offer it
    $morning = F::gym($this->user, '2026-06-12', '07:00');
    $evening = F::gym($this->user, '2026-06-12', '19:00');
    $session = F::write($this->user, ['local_date' => '2026-06-12', 'sentence' => 'plank 3x60']);
    $block = $this->getJson("/api/v1/strength/activities/{$evening->id}")->assertOk();
    $block->assertJsonPath('session', null)->assertJsonPath('can_log', true)->assertJsonCount(1, 'candidates')
        ->assertJsonPath('candidates.0.id', $session->id)->assertJsonPath('candidates.0.sentence', 'plank 3x60');

    $this->patchJson("/api/v1/strength/sessions/{$session->id}", ['activity_id' => $evening->id, 'version' => $block->json('candidates.0.version')])->assertOk()
        ->assertJsonPath('session.activity_id', $evening->id)->assertJsonPath('link.state', 'linked')->assertJsonPath('activity.id', $evening->id);
    $this->getJson("/api/v1/strength/activities/{$evening->id}")->assertOk()
        ->assertJsonPath('session.session.id', $session->id)->assertJsonPath('can_log', false)->assertJsonPath('candidates', []);
    $this->getJson("/api/v1/strength/activities/{$morning->id}")->assertOk()
        ->assertJsonPath('session', null)->assertJsonPath('can_log', true)->assertJsonPath('candidates', []);

    // tied to an activity of another day, it is that day's
    $later = F::gym($this->user, '2026-06-14', '10:00');
    $moved = F::write($this->user, ['local_date' => '2026-06-13', 'sentence' => 'zgibovi 3x8']);
    $this->patchJson("/api/v1/strength/sessions/{$moved->id}", ['activity_id' => $later->id])->assertOk()
        ->assertJsonPath('session.local_date', '2026-06-14')->assertJsonPath('session.activity_id', $later->id);
    // and a session stays tied: there is no untying it
    $this->patchJson("/api/v1/strength/sessions/{$moved->id}", ['activity_id' => null])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'required');
});

it('makes a session of its sets and composes the sentence from them', function () {
    $session = F::write($this->user, setsSession());
    $r = F::session($this->user, $session);

    expect($r['session'])->toMatchArray(['status' => 'parsed', 'source' => 'manual', 'manual' => true, 'editable' => ['sentence' => false, 'exercises' => true]])
        ->and($r['session']['sentence'])->toBe(implode("\n", [
            'Back Squat: 1x5 40 kg (zagrevanje), 3x5 80 kg',
            'Pullups: 2x8, 1x7',
            'Plank: 2x60 s',
            'Bulgarian Split Squat: 1x8/8 20 kg',
            "Farmer's Walk: 1x40 m 48 kg",
        ]));
    $ex = $r['exercises'];
    expect($ex)->toHaveCount(5)
        ->and($ex[0]['name'])->toBe('Back Squat')
        ->and($ex[0]['name_sr'])->toBe('zadnji čučanj')
        ->and($ex[0]['top_set']['weight_kg'])->toEqual(80)
        ->and($ex[0]['working_sets'])->toBe(3)
        ->and($ex[1]['sets'][0]['weight_kg'])->toBeNull()          // bodyweight: null, never 0
        ->and($ex[1]['tonnage_kg'])->toBeNull()                    // a reps movement has no tonnage
        ->and($ex[3]['sets'][0]['per_side'])->toBeTrue()
        ->and($ex[3]['tonnage_kg'])->toEqual(320.0);              // 8 reps x 2 sides x 20 kg total
    // squat 5x40 (warm-up counts in tonnage) + 3x5x80, split squat 2 x 8 x 20
    expect($r['totals']['tonnage_kg'])->toEqual(200 + 1200 + 320)
        ->and($r['totals']['tonnage_partial'])->toBeFalse()
        ->and($r['totals']['sets'])->toBe(11)
        ->and($r['totals']['working_sets'])->toBe(10);
    // fractional sets per muscle: squat 3 working (quads 3, glutes 1.5), split squat 1 (quads 1, glutes .5)
    $sets = collect($r['muscles']['sets'])->keyBy('muscle');
    expect($sets['quadriceps']['sets'])->toEqual(4.0)
        ->and($sets['glutes']['sets'])->toEqual(2.0)
        ->and($r['muscles']['primary'])->toContain('quadriceps', 'lats', 'abdominals')
        ->and($r['muscles']['secondary'])->not->toContain('quadriceps');
    expect(UserExercise::query()->count())->toBe(5);

    // the same client_id again is the same session
    $again = F::write($this->user, ['client_id' => $session->client_id] + setsSession());
    expect($again->id)->toBe($session->id)->and(StrengthSession::query()->count())->toBe(1)->and(StrengthSet::query()->count())->toBe(11);
});

it('stores a bodyweight set with null kilograms and refuses 0 kg and an empty set', function () {
    $pullups = fn (array $set) => ['local_date' => '2026-06-15', 'exercises' => [['exercise' => 'Pullups', 'sets' => [$set]]]];
    $session = F::write($this->user, $pullups(['reps' => 8, 'weight_kg' => null]));
    expect(StrengthSet::query()->first()->weight_kg)->toBeNull()
        ->and(collect(F::session($this->user, $session)['caveats'])->pluck('code'))->not->toContain('tonnage_floor');   // a reps movement has no tonnage to floor

    expect(refusedFields(fn () => F::write($this->user, $pullups(['reps' => 5, 'weight_kg' => 0]))))->toBe(['exercises.0.sets.0.weight_kg' => ['positive']])
        ->and(refusedFields(fn () => F::write($this->user, $pullups(['kind' => 'normal']))))->toBe(['exercises.0.sets.0' => ['set_empty']])
        ->and(StrengthSession::query()->count())->toBe(1);

    // a weighted movement with a set that has no weight: its tonnage is a floor
    $squat = F::write($this->user, ['local_date' => '2026-06-16', 'exercises' => [['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 80], ['reps' => 5]]]]]);
    $shown = F::session($this->user, $squat);
    expect($shown['exercises'][0]['tonnage_partial'])->toBeTrue()->and(collect($shown['caveats'])->pluck('code'))->toContain('tonnage_floor');
});

it('is a sentence or sets, never both, and without an activity it needs its day', function () {
    $plank = [['exercise' => 'Plank', 'sets' => [['seconds' => 30]]]];
    expect(refusedFields(fn () => F::write($this->user, ['local_date' => '2026-06-16', 'sentence' => 'x', 'exercises' => $plank])))->toBe(['sentence' => ['sentence_or_exercises']])
        ->and(refusedFields(fn () => F::write($this->user, ['exercises' => $plank])))->toBe(['local_date' => ['required']])
        ->and(StrengthSession::query()->count())->toBe(0);
});

it('links a standalone session to the one gym activity of its day, now or when it arrives', function () {
    $gym = F::gym($this->user, '2026-06-15', '07:00');
    $r = F::write($this->user, ['local_date' => '2026-06-15', 'exercises' => [['exercise' => 'Plank', 'sets' => [['seconds' => 30]]]]]);
    expect($r->activity_id)->toBe($gym->id);

    // written first, the watch's activity arrives later (the import creates it)
    $s = F::write($this->user, ['local_date' => '2026-06-16', 'time' => '19:00', 'sentence' => 'zgibovi 3x8']);
    expect($s->activity_id)->toBeNull()->and(F::session($this->user, $s)['link']['state'])->toBe('unlinked');
    $later = F::gym($this->user, '2026-06-16', '18:00');
    expect($s->refresh()->activity_id)->toBe($later->id);

    // two gym activities that day and no time to choose by: neither, and both are offered
    F::gym($this->user, '2026-06-12', '07:00');
    F::gym($this->user, '2026-06-12', '19:00');
    $t = F::session($this->user, F::write($this->user, ['local_date' => '2026-06-12', 'sentence' => 'plank']));
    expect($t['session']['activity_id'])->toBeNull()
        ->and($t['link']['candidates'])->toHaveCount(2)->and(collect($t['caveats'])->pluck('code'))->toContain('link_choice');
    // with a time, the one whose span holds it
    $u = F::write($this->user, ['local_date' => '2026-06-12', 'time' => '19:40', 'sentence' => 'plank']);
    expect($u->activity_id)->not->toBeNull();
});

it('resolves a typed name exactly and makes an English-only movement of the user\'s own', function () {
    F::book($this->user, $this->cat['Back_Squat'], ['čučanj']);
    $r = F::session($this->user, F::write($this->user, ['local_date' => '2026-06-15', 'exercises' => [
        ['name' => 'cucanj', 'sets' => [['reps' => 5, 'weight_kg' => 70]]],
        ['name' => 'Sled Push', 'metric' => 'distance', 'sets' => [['distance_m' => 20, 'weight_kg' => 60]]],
    ]]));
    expect($r['exercises'][0]['exercise_id'])->toBe('Back_Squat')
        ->and($r['exercises'][1]['name'])->toBe('Sled Push')
        ->and($r['exercises'][1]['exercise_id'])->toBeNull();

    $named = fn (string $name) => ['local_date' => '2026-06-15', 'exercises' => [['name' => $name, 'sets' => [['reps' => 1]]]]];
    expect(refusedFields(fn () => F::write($this->user, $named('Sanke guranje'))))->toBeNull()
        ->and(refusedFields(fn () => F::write($this->user, $named('guranje šipke'))))->toBe(['exercises.0.name' => ['name_not_english']]);
});

it('names the movements of a session row and of a candidate with the Serbian gloss beside the English name', function () {
    F::write($this->user, ['local_date' => '2026-06-15', 'time' => '07:00', 'exercises' => [
        ['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 80]]],
        ['exercise' => 'Plank', 'sets' => [['seconds' => 40]]],
    ]]);

    $row = F::wire(SessionListPayload::build(Context::for($this->user), ['limit' => '1']))['sessions'][0];
    expect($row['names'])->toBe(['Back Squat', 'Plank'])
        ->and($row['movements'][0])->toBe(['name' => 'Back Squat', 'name_sr' => 'zadnji čučanj'])
        ->and(array_column($row['movements'], 'name'))->toBe($row['names']);

    // the watch's activity of that day, later than the session: the standalone one is offered with the same names
    $gym = F::gym($this->user, '2026-06-15', '19:00');
    $session = StrengthSession::query()->firstOrFail();
    $session->forceFill(['activity_id' => null])->save();
    $c = $this->getJson("/api/v1/strength/activities/{$gym->id}")->assertOk()->json('candidates.0');
    expect($c['names'])->toBe(['Back Squat', 'Plank'])
        ->and($c['movements'][0])->toBe(['name' => 'Back Squat', 'name_sr' => 'zadnji čučanj']);
});
