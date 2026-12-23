<?php

use App\Models\Activity;
use App\Models\StrengthSession;
use App\Models\StrengthSet;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The manual set logger's writes: a session with exercises and sets (nullable kilograms, per-side
| sets, warm-ups), the composed sentence, client_id idempotency, field-by-field edits, 409 on a
| stale version and on a second session for one activity, a free-text sentence stored as pending,
| imported sessions edited like any other, and the link between a standalone session and its gym
| activity.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

function manualSession(array $extra = []): array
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

it('creates a manual session with its sets and composes the sentence from them', function () {
    $r = $this->postJson('/api/v1/strength/sessions', manualSession())->assertCreated();

    $r->assertJsonPath('session.status', 'parsed')
        ->assertJsonPath('session.source', 'manual')
        ->assertJsonPath('session.manual', true)
        ->assertJsonPath('session.editable.exercises', true)
        ->assertJsonPath('written.created', true);
    expect($r->json('session.sentence'))->toBe(implode("\n", [
        'Back Squat: 1x5 40 kg (zagrevanje), 3x5 80 kg',
        'Pullups: 2x8, 1x7',
        'Plank: 2x60 s',
        'Bulgarian Split Squat: 1x8/8 20 kg',
        "Farmer's Walk: 1x40 m 48 kg",
    ]));
    $ex = $r->json('exercises');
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
    expect($r->json('totals.tonnage_kg'))->toEqual(200 + 1200 + 320)
        ->and($r->json('totals.tonnage_partial'))->toBeFalse()
        ->and($r->json('totals.sets'))->toBe(11)
        ->and($r->json('totals.working_sets'))->toBe(10);
    // fractional sets per muscle: squat 3 working (quads 3, glutes 1.5), split squat 1 (quads 1, glutes .5)
    $sets = collect($r->json('muscles.sets'))->keyBy('muscle');
    expect($sets['quadriceps']['sets'])->toEqual(4.0)
        ->and($sets['glutes']['sets'])->toEqual(2.0)
        ->and($r->json('muscles.primary'))->toContain('quadriceps', 'lats', 'abdominals')
        ->and($r->json('muscles.secondary'))->not->toContain('quadriceps');
    expect(UserExercise::query()->count())->toBe(5);
});

it('stores a bodyweight set with null kilograms and refuses 0 kg and an empty set', function () {
    $r = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [
        ['exercise' => 'Pullups', 'sets' => [['reps' => 8, 'weight_kg' => null]]],
    ]])->assertCreated();
    expect(StrengthSet::query()->first()->weight_kg)->toBeNull();
    $line = $r->json('exercises.0.id');

    $this->postJson("/api/v1/strength/session-exercises/{$line}/sets", ['reps' => 5, 'weight_kg' => 0])
        ->assertUnprocessable()->assertJsonPath('errors.weight_kg.0', 'positive');
    $this->postJson("/api/v1/strength/session-exercises/{$line}/sets", ['kind' => 'normal'])
        ->assertUnprocessable()->assertJsonPath('errors.reps.0', 'set_empty');
});

it('answers a repeated create with the row it made the first time', function () {
    $body = manualSession();
    $first = $this->postJson('/api/v1/strength/sessions', $body)->assertCreated();
    $again = $this->postJson('/api/v1/strength/sessions', $body)->assertOk();
    expect($again->json('session.id'))->toBe($first->json('session.id'))
        ->and($again->json('written.created'))->toBeFalse()
        ->and(StrengthSession::query()->count())->toBe(1)
        ->and(StrengthSet::query()->count())->toBe(11);

    $sid = $first->json('session.id');
    $exercise = ['client_id' => F::uuid(), 'exercise' => 'Goblet_Squat', 'sets' => [['reps' => 10, 'weight_kg' => 24]]];
    $this->postJson("/api/v1/strength/sessions/{$sid}/exercises", $exercise)->assertCreated();
    $this->postJson("/api/v1/strength/sessions/{$sid}/exercises", $exercise)->assertOk()->assertJsonPath('written.created', false);
    $line = collect($this->getJson("/api/v1/strength/sessions/{$sid}")->json('exercises'))->firstWhere('name', 'Goblet Squat');
    expect($line['sets'])->toHaveCount(1);

    $set = ['client_id' => F::uuid(), 'reps' => 10, 'weight_kg' => 28];
    $this->postJson("/api/v1/strength/session-exercises/{$line['id']}/sets", $set)->assertCreated();
    $this->postJson("/api/v1/strength/session-exercises/{$line['id']}/sets", $set)->assertOk();
    expect(StrengthSet::query()->where('strength_session_exercise_id', $line['id'])->count())->toBe(2);
});

it('addresses a row by the client_id it was created with (the offline outbox)', function () {
    $sessionCid = F::uuid();
    $this->postJson('/api/v1/strength/sessions', ['client_id' => $sessionCid, 'local_date' => '2026-06-16'])->assertCreated();
    $lineCid = F::uuid();
    $this->postJson("/api/v1/strength/sessions/{$sessionCid}/exercises", ['client_id' => $lineCid, 'exercise' => 'Back_Squat'])->assertCreated();
    $setCid = F::uuid();
    $this->postJson("/api/v1/strength/session-exercises/{$lineCid}/sets", ['client_id' => $setCid, 'reps' => 3, 'weight_kg' => 90])->assertCreated();
    $this->patchJson("/api/v1/strength/sets/{$setCid}", ['reps' => 2])->assertOk();
    $r = $this->getJson("/api/v1/strength/sessions/{$sessionCid}")->assertOk();
    expect($r->json('exercises.0.sets.0.reps'))->toBe(2)
        ->and($r->json('session.sentence'))->toBe('Back Squat: 1x2 90 kg');
});

it('merges an edit field by field: absent leaves alone, null clears', function () {
    $r = $this->postJson('/api/v1/strength/sessions', manualSession())->assertCreated();
    $set = $r->json('exercises.0.sets.1');
    expect($set['version'])->toBe(1);

    $u = $this->patchJson("/api/v1/strength/sets/{$set['id']}", ['weight_kg' => 82.5, 'version' => 1])->assertOk();
    $after = collect($u->json('exercises.0.sets'))->firstWhere('id', $set['id']);
    expect($after['weight_kg'])->toEqual(82.5)->and($after['reps'])->toBe(5)->and($after['version'])->toBe(2);
    expect($u->json('session.sentence'))->toStartWith('Back Squat: 1x5 40 kg (zagrevanje), 1x5 82,5 kg, 2x5 80 kg');

    $c = $this->patchJson("/api/v1/strength/sets/{$set['id']}", ['weight_kg' => null])->assertOk();
    expect(collect($c->json('exercises.0.sets'))->firstWhere('id', $set['id'])['weight_kg'])->toBeNull()
        ->and($c->json('exercises.0.tonnage_partial'))->toBeTrue()
        ->and(collect($c->json('caveats'))->pluck('code'))->toContain('tonnage_floor');

    $sid = $r->json('session.id');
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['note' => 'lako'])->assertOk()->assertJsonPath('session.note', 'lako')
        ->assertJsonPath('session.time', '18:30');
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['note' => null])->assertOk()->assertJsonPath('session.note', null);
});

it('refuses an edit that names an older version with 409 and the row as it is now', function () {
    $r = $this->postJson('/api/v1/strength/sessions', manualSession())->assertCreated();
    $set = $r->json('exercises.0.sets.1');
    $this->patchJson("/api/v1/strength/sets/{$set['id']}", ['reps' => 4, 'version' => 1])->assertOk();
    $this->patchJson("/api/v1/strength/sets/{$set['id']}", ['reps' => 3, 'version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('version', 2)->assertJsonPath('current.reps', 4);

    $sid = $r->json('session.id');
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['note' => 'a', 'version' => 1])->assertOk();
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['note' => 'b', 'version' => 1])->assertStatus(409)->assertJsonPath('code', 'stale');
    // server-made changes (the composed sentence) never raise a version
    $line = $r->json('exercises.0');
    $this->postJson("/api/v1/strength/session-exercises/{$line['id']}/sets", ['reps' => 5, 'weight_kg' => 80])->assertCreated();
    $this->patchJson("/api/v1/strength/session-exercises/{$line['id']}", ['note' => 'pojas', 'version' => $line['version']])->assertOk();
});

it('adds, removes and reorders exercises and sets of a manual session', function () {
    $r = $this->postJson('/api/v1/strength/sessions', manualSession())->assertCreated();
    $sid = $r->json('session.id');
    $ids = collect($r->json('exercises'))->pluck('id')->all();

    $o = $this->postJson("/api/v1/strength/sessions/{$sid}/order", ['exercises' => array_reverse($ids)])->assertOk();
    expect($o->json('exercises.0.name'))->toBe("Farmer's Walk")->and($o->json('session.sentence'))->toStartWith("Farmer's Walk");
    $this->postJson("/api/v1/strength/sessions/{$sid}/order", ['exercises' => [$ids[0]]])
        ->assertUnprocessable()->assertJsonPath('errors.exercises.0', 'order_mismatch');

    $d = $this->deleteJson("/api/v1/strength/session-exercises/{$ids[2]}")->assertOk();
    expect($d->json('exercises'))->toHaveCount(4)->and($d->json('session.sentence'))->not->toContain('Plank');

    $squat = collect($d->json('exercises'))->firstWhere('name', 'Back Squat');
    $sets = collect($squat['sets'])->pluck('id')->all();
    $s = $this->postJson("/api/v1/strength/session-exercises/{$squat['id']}/order", ['sets' => array_reverse($sets)])->assertOk();
    $after = collect($s->json('exercises'))->firstWhere('name', 'Back Squat');
    expect($after['sets'][3]['kind'])->toBe('warmup');

    $this->deleteJson("/api/v1/strength/sets/{$sets[0]}")->assertOk();
    expect(StrengthSet::query()->where('strength_session_exercise_id', $squat['id'])->count())->toBe(3);

    $n = $this->postJson("/api/v1/strength/sessions/{$sid}/exercises", ['exercise' => 'Goblet_Squat', 'position' => 0, 'sets' => [['reps' => 12, 'weight_kg' => 20]]])->assertCreated();
    expect($n->json('exercises.0.name'))->toBe('Goblet Squat');
});

it('stores a typed sentence verbatim as pending, with no sets to edit until it is processed', function () {
    $text = "čučanj 5x5 80\nzgibovi 3x8";
    $r = $this->postJson('/api/v1/strength/sessions', ['client_id' => F::uuid(), 'local_date' => '2026-06-16', 'sentence' => $text])->assertCreated();
    $r->assertJsonPath('session.status', 'pending')->assertJsonPath('session.source', 'app')
        ->assertJsonPath('session.sentence', $text)->assertJsonPath('session.editable.sentence', true)
        ->assertJsonPath('exercises', [])->assertJsonPath('muscles', null);
    expect(collect($r->json('caveats'))->pluck('code'))->toContain('pending');
    $sid = $r->json('session.id');

    $this->postJson("/api/v1/strength/sessions/{$sid}/exercises", ['exercise' => 'Back_Squat'])->assertStatus(409)->assertJsonPath('code', 'not_parsed');
    $this->patchJson("/api/v1/strength/sessions/{$sid}", ['sentence' => 'čučanj 5x5 82,5'])->assertOk()->assertJsonPath('session.sentence', 'čučanj 5x5 82,5');
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-16', 'sentence' => 'x', 'exercises' => [['exercise' => 'Plank', 'sets' => [['seconds' => 30]]]]])
        ->assertUnprocessable()->assertJsonPath('errors.sentence.0', 'sentence_or_exercises');

    $list = $this->getJson('/api/v1/strength/sessions?status=pending')->assertOk();
    expect($list->json('sessions'))->toHaveCount(1)->and($list->json('sessions.0.sets'))->toBeNull()->and($list->json('counts.pending'))->toBe(1);
});

it('keeps one session per activity: a second one is 409 activity_taken', function () {
    $gym = F::gym($this->user, '2026-06-15');
    $r = $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'exercises' => [['exercise' => 'Plank', 'sets' => [['seconds' => 45]]]]])->assertCreated();
    $r->assertJsonPath('session.local_date', '2026-06-15')->assertJsonPath('session.time', '18:00')
        ->assertJsonPath('activity.id', $gym->id)->assertJsonPath('activity.moving_time_s', 3600)->assertJsonPath('link.state', 'linked');

    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'sentence' => 'plank'])
        ->assertStatus(409)->assertJsonPath('code', 'activity_taken')->assertJsonPath('session_id', $r->json('session.id'));
    $other = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-14', 'sentence' => 'plank'])->assertCreated();
    $this->patchJson('/api/v1/strength/sessions/'.$other->json('session.id'), ['activity_id' => $gym->id])
        ->assertStatus(409)->assertJsonPath('code', 'activity_taken');

    $run = Activity::factory()->for($this->user)->on('2026-06-15')->create(['sport_type' => 'Run']);
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $run->id, 'sentence' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'activity_not_gym');
});

it('links a standalone session to the one gym activity of its day, now or when it arrives', function () {
    $gym = F::gym($this->user, '2026-06-15', '07:00');
    $r = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [['exercise' => 'Plank', 'sets' => [['seconds' => 30]]]]])->assertCreated();
    $r->assertJsonPath('session.activity_id', $gym->id);

    // logged first, the watch's activity arrives later (the import creates it)
    $s = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-16', 'time' => '19:00', 'sentence' => 'zgibovi 3x8'])->assertCreated();
    $s->assertJsonPath('session.activity_id', null)->assertJsonPath('link.state', 'unlinked');
    $later = F::gym($this->user, '2026-06-16', '18:00');
    expect(StrengthSession::query()->find($s->json('session.id'))->activity_id)->toBe($later->id);

    // two gym activities that day and no time to choose by: neither, and both are offered
    F::gym($this->user, '2026-06-12', '07:00');
    F::gym($this->user, '2026-06-12', '19:00');
    $t = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-12', 'sentence' => 'plank'])->assertCreated();
    $t->assertJsonPath('session.activity_id', null);
    expect($t->json('link.candidates'))->toHaveCount(2)->and(collect($t->json('caveats'))->pluck('code'))->toContain('link_choice');
    // with a time, the one whose span holds it
    $u = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-12', 'time' => '19:40', 'sentence' => 'plank'])->assertCreated();
    expect($u->json('session.activity_id'))->not->toBeNull();
});

it('edits an imported session like any other, keeping its source', function () {
    $imported = StrengthSession::factory()->for($this->user)->parsed()->create(['source' => 'import', 'sentence' => 'čučanj 3x5 80']);
    $book = F::book($this->user, $this->cat['Back_Squat'], ['čučanj']);
    $line = $imported->exercises()->create(['user_exercise_id' => $book->id, 'line' => 'čučanj 3x5 80', 'name' => 'Back Squat', 'metric' => 'weight_reps', 'basis' => 'text']);
    $set = $line->sets()->create(['strength_session_id' => $imported->id, 'user_exercise_id' => $book->id, 'reps' => 5, 'weight_kg' => 80.0]);

    $detail = $this->getJson("/api/v1/strength/sessions/{$imported->id}")->assertOk();
    $detail->assertJsonPath('session.source', 'import')
        ->assertJsonPath('session.editable', ['exercises' => false, 'sets' => true, 'sentence' => false, 'details' => true, 'delete' => true]);
    expect(collect($this->getJson('/api/v1/strength/sessions')->json('sessions'))->firstWhere('id', $imported->id))
        ->toMatchArray(['source' => 'import']);

    $this->patchJson("/api/v1/strength/sessions/{$imported->id}", ['note' => 'synthetic note'])->assertOk()->assertJsonPath('session.note', 'synthetic note');
    $this->patchJson("/api/v1/strength/sets/{$set->id}", ['weight_kg' => 85])->assertOk()
        ->assertJsonPath('session.corrected_by_athlete', true)->assertJsonPath('exercises.0.basis', 'athlete');
    $waiting = StrengthSession::factory()->for($this->user)->create(['source' => 'import', 'sentence' => 'synthetic 3x5']);
    $this->patchJson("/api/v1/strength/sessions/{$waiting->id}", ['sentence' => 'synthetic 3x6'])->assertOk()->assertJsonPath('session.sentence', 'synthetic 3x6');
    $this->deleteJson("/api/v1/strength/sessions/{$waiting->id}")->assertSuccessful();
    expect(StrengthSession::query()->find($waiting->id))->toBeNull();
});

it('takes set corrections on a parsed sentence and keeps the sentence as written', function () {
    $session = StrengthSession::factory()->for($this->user)->parsed()->create(['source' => 'ai', 'sentence' => 'čučanj 3x5 80']);
    $book = F::book($this->user, $this->cat['Back_Squat'], ['čučanj']);
    $line = $session->exercises()->create(['user_exercise_id' => $book->id, 'line' => 'čučanj 3x5 80', 'name' => 'Back Squat', 'metric' => 'weight_reps', 'basis' => 'text']);
    $set = $line->sets()->create(['strength_session_id' => $session->id, 'user_exercise_id' => $book->id, 'reps' => 5, 'weight_kg' => 80.0]);

    $r = $this->patchJson("/api/v1/strength/sets/{$set->id}", ['weight_kg' => 85])->assertOk();
    $r->assertJsonPath('session.sentence', 'čučanj 3x5 80')->assertJsonPath('session.corrected_by_athlete', true)
        ->assertJsonPath('exercises.0.basis', 'athlete');
    $this->postJson("/api/v1/strength/sessions/{$session->id}/exercises", ['exercise' => 'Plank'])
        ->assertStatus(409)->assertJsonPath('code', 'not_manual');
});

it('resolves a typed name exactly and makes an English-only movement of the user\'s own', function () {
    F::book($this->user, $this->cat['Back_Squat'], ['čučanj']);
    $r = $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [
        ['name' => 'cucanj', 'sets' => [['reps' => 5, 'weight_kg' => 70]]],
        ['name' => 'Sled Push', 'metric' => 'distance', 'sets' => [['distance_m' => 20, 'weight_kg' => 60]]],
    ]])->assertCreated();
    expect($r->json('exercises.0.exercise_id'))->toBe('Back_Squat')
        ->and($r->json('exercises.1.name'))->toBe('Sled Push')
        ->and($r->json('exercises.1.exercise_id'))->toBeNull();

    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [['name' => 'Sanke guranje', 'sets' => [['reps' => 1]]]]])
        ->assertCreated();
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [['name' => 'guranje šipke', 'sets' => [['reps' => 1]]]]])
        ->assertUnprocessable()->assertJsonPath('errors.name.0', 'name_not_english');
});

it('deletes a session with its exercises and sets', function () {
    $r = $this->postJson('/api/v1/strength/sessions', manualSession())->assertCreated();
    $this->deleteJson('/api/v1/strength/sessions/'.$r->json('session.id'))->assertNoContent();
    expect(StrengthSession::query()->count())->toBe(0)->and(StrengthSet::query()->count())->toBe(0);
});

it('names the movements of a session row and of a candidate with the Serbian gloss beside the English name', function () {
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'time' => '07:00', 'exercises' => [
        ['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 80]]],
        ['exercise' => 'Plank', 'sets' => [['seconds' => 40]]],
    ]])->assertCreated();

    $row = $this->getJson('/api/v1/strength/sessions?limit=1')->assertOk()->json('sessions.0');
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
