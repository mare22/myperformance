<?php

use App\Domain\Strength\SessionWriter;
use App\Models\Photo;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The exercises of a session written by hand: all of them at once on a session that has its sets
| or whose sentence still waits (PUT .../exercises), a session made of them (POST with
| `exercises`), and the delete. What the sentence said, the notes, the kind and the RPE of a set
| survive an edit; a write sent again after its answer was lost changes nothing.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
    $this->gym = F::gym($this->user, '2026-06-15');
});

/** A session the coach parsed from a sentence: a squat on two lines, pull-ups with a note between them. */
function parsedSession(): StrengthSession
{
    $user = test()->user;
    $session = F::write($user, ['activity_id' => test()->gym->id, 'sentence' => "noge:\nčučanj 2x5 80\nzgibovi 8 7\nčučanj 3 90"]);

    return UserScope::actingAs($user, fn () => (new SessionWriter($user))->applyParse($session, ['context' => ['noge:'], 'items' => [
        ['line' => 'čučanj 2x5 80', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'note' => 'pojas',
            'sets' => [['reps' => 5, 'weight_kg' => 80, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 80, 'rpe' => 7.5]]],
        ['line' => 'zgibovi 8 7', 'exercise' => 'Pullups', 'metric' => 'reps', 'basis' => 'text', 'note' => 'nadhvat', 'sets' => [['reps' => 8], ['reps' => 7]]],
        ['line' => 'čučanj 3 90', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => [['reps' => 3, 'weight_kg' => 90, 'kind' => 'failure']]],
    ]])['session']);
}

/** The body that would send a session's cards back as they are. */
function bodyOf(StrengthSession|int $session): array
{
    $id = $session instanceof StrengthSession ? $session->id : $session;
    $session = StrengthSession::query()->findOrFail($id);
    $shown = test()->getJson("/api/v1/strength/activities/{$session->activity_id}")->assertOk()->json('session');

    return ['version' => $shown['session']['version'], 'exercises' => array_map(fn (array $card) => [
        'line_ids' => $card['line_ids'],
        ...($card['user_exercise_id'] === null ? ['name' => $card['name']] : ['user_exercise_id' => $card['user_exercise_id']]),
        'count' => $card['count'], 'per_side' => $card['per_side'],
        'sets' => array_map(fn (array $set) => array_diff_key($set, ['record' => 1]), $card['sets']),
    ], $shown['cards'])];
}

/** An exercise as a request writes it. */
function item(string $slug, array $sets, string $count = 'reps', bool $side = false, array $extra = []): array
{
    return $extra + ['exercise' => $slug, 'count' => $count, 'per_side' => $side, 'sets' => $sets];
}

/** Every line as stored: [name, metric, basis, line, note, sets as "reps x kg kind rpe"]. */
function stored(StrengthSession $session): array
{
    return $session->exercises()->with('sets')->get()->map(fn (StrengthSessionExercise $e) => [$e->name, $e->metric->value, $e->basis->value ?? $e->basis, $e->line, $e->note,
        $e->sets->map(fn (StrengthSet $s) => trim(($s->reps ?? $s->seconds ?? $s->distance_m).($s->per_side ? '/side' : '').($s->weight_kg === null ? '' : ' x '.$s->weight_kg)
            .($s->kind->value === 'normal' ? '' : ' '.$s->kind->value).($s->rpe === null ? '' : ' @'.$s->rpe)))->all()])->all();
}

it('writes the session exactly as sent: another order, sets moved, added and gone, the sentence\'s words and notes kept', function () {
    $session = parsedSession();
    $body = bodyOf($session);
    expect($body['exercises'])->toHaveCount(2)->and($body['exercises'][0]['line_ids'])->toHaveCount(2);
    [$squat, $pullups] = $body['exercises'];
    // pull-ups first with one set less, the squat's last set moved to the front, a set and an exercise more
    array_pop($pullups['sets']);
    array_unshift($squat['sets'], array_pop($squat['sets']));
    $squat['sets'][] = ['reps' => 8, 'weight_kg' => 60, 'seconds' => null, 'distance_m' => null];
    $lines = $session->exercises()->pluck('id')->all();

    $r = $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => $body['version'], 'exercises' => [
        $pullups, $squat, item('Plank', [['seconds' => 60]], 'time')]])->assertOk();

    expect(stored($session))->toBe([
        ['Pullups', 'reps', 'athlete', 'zgibovi 8 7', 'nadhvat', ['8']],
        ['Back Squat', 'weight_reps', 'athlete', 'čučanj 2x5 80', 'pojas', ['3 x 90 failure', '5 x 80 warmup', '5 x 80 @7.5', '8 x 60']],
        ['Plank', 'time', 'athlete', '', null, ['60']],
    ]);
    // the first line an exercise came from keeps its id, the one it swallowed is gone
    expect($session->exercises()->pluck('id')->all())->toBe([$lines[1], $lines[0], $r->json('cards.2.line_ids.0')])
        ->and($session->sets()->pluck('position')->all())->toBe([0, 1, 2, 3, 4, 5])
        ->and($session->sets()->pluck('set_index')->all())->toBe([0, 0, 1, 2, 3, 0]);
    $r->assertJsonPath('session.version', $body['version'] + 1)->assertJsonPath('session.corrected_by_athlete', true)
        ->assertJsonPath('session.sentence', $session->sentence)->assertJsonPath('session.source', 'app')
        ->assertJsonPath('session.editable', ['sentence' => false, 'exercises' => true])
        ->assertJsonPath('written', ['type' => 'session', 'id' => $session->id, 'created' => false]);
    expect(array_column($r->json('cards'), 'name'))->toBe(['Pullups', 'Back Squat', 'Plank'])
        ->and($session->refresh()->parsed_by)->toBe('ai')->and($session->context)->toBe(['noge:']);
});

it('joins the notes of an exercise written on several lines, also when only the first line is named', function (bool $all) {
    $session = parsedSession();
    [$squat, $pullups, $heavy] = $session->exercises()->pluck('id')->all();
    StrengthSessionExercise::query()->findOrFail($heavy)->update(['note' => 'bez pojasa']);
    $notes = fn () => $session->exercises()->pluck('note', 'id')->all();
    $send = function (array $body, array $exercises) use ($session, $all): void {
        $exercises = array_map(fn (array $e) => ['line_ids' => $all ? $e['line_ids'] : [$e['line_ids'][0]]] + $e, $exercises);
        $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => $body['version'], 'exercises' => $exercises])->assertOk();
    };

    // only the pull-ups change: the squat's second line goes, its note does not
    $body = bodyOf($session);
    $body['exercises'][1]['sets'][] = ['reps' => 6];
    $send($body, $body['exercises']);
    expect($notes())->toBe([$squat => 'pojas; bez pojasa', $pullups => 'nadhvat']);

    // another edit joins nothing twice, and a removed exercise leaves its note to nobody
    $body = bodyOf($session);
    $body['exercises'][0]['sets'][0]['reps'] = 6;
    $send($body, [$body['exercises'][0]]);
    expect($notes())->toBe([$squat => 'pojas; bez pojasa']);
})->with(['every line named' => true, 'the first line named' => false]);

it('gives the same note once, and none where no line had one', function () {
    $session = parsedSession();
    $session->exercises()->update(['note' => 'pojas']);
    $body = bodyOf($session);
    $body['exercises'][0]['sets'][0]['reps'] = 6;
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk();
    expect($session->exercises()->pluck('note')->all())->toBe(['pojas', 'pojas']);

    $session->exercises()->update(['note' => null]);
    $body = bodyOf($session);
    $body['exercises'][0]['sets'][0]['reps'] = 7;
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk();
    expect($session->exercises()->pluck('note')->all())->toBe([null, null]);
});

it('changes the exercise of a line, how it is counted and its sides, and stores the metric that follows', function () {
    $session = parsedSession();
    $body = bodyOf($session);
    $first = $body['exercises'][0]['line_ids'];
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => $body['version'], 'exercises' => [
        item('Bulgarian_Split_Squat', [['reps' => 10, 'weight_kg' => 24]], 'reps', true, ['line_ids' => $first]),
        item('Pullups', [['reps' => 8], ['reps' => 5, 'weight_kg' => 10]]),
        item('Farmers_Walk', [['distance_m' => 40, 'weight_kg' => 48]], 'distance'),
        item('Goblet_Squat', [['reps' => 10]]),
        item('Plank', [['seconds' => 30.5, 'weight_kg' => 10]], 'time', true),
    ]])->assertOk();
    expect(array_map(fn (array $l) => [$l[0], $l[1], $l[3], $l[5]], stored($session)))->toBe([
        ['Bulgarian Split Squat', 'weight_reps', 'čučanj 2x5 80', ['10/side x 24']],
        ['Pullups', 'weight_reps', '', ['8', '5 x 10']],
        ['Farmer\'s Walk', 'distance', '', ['40 x 48']],
        ['Goblet Squat', 'reps', '', ['10']],
        ['Plank', 'time', '', ['30.5/side x 10']],
    ]);
});

it('keeps the sets in the order they were sent when they do not all carry the same values', function () {
    $session = parsedSession();
    $sets = [['seconds' => 40], ['reps' => 12, 'weight_kg' => 5], ['weight_kg' => 20], ['reps' => 9]];
    $r = $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => $session->version, 'exercises' => [
        item('Plank', $sets, 'time'), item('Pullups', [['reps' => 3]], 'reps', false, ['line_ids' => [$session->exercises()->value('id')]])]])->assertOk();
    expect(array_column($r->json('exercises'), 'name'))->toBe(['Plank', 'Pullups'])
        ->and(array_map(fn (array $s) => array_filter(['reps' => $s['reps'], 'weight_kg' => $s['weight_kg'], 'seconds' => $s['seconds']]), $r->json('exercises.0.sets')))->toEqual($sets);
    // and so does a session made of them
    $gym = F::gym($this->user, '2026-06-14');
    $made = $this->postJson('/api/v1/strength/sessions', ['activity_id' => $gym->id, 'exercises' => [item('Plank', $sets, 'time')]])->assertCreated();
    expect(array_map(fn (array $s) => array_filter(['reps' => $s['reps'], 'weight_kg' => $s['weight_kg'], 'seconds' => $s['seconds']]), $made->json('exercises.0.sets')))->toEqual($sets);
});

it('edits a session of its own sets too, and composes its sentence again', function () {
    $session = F::log($this->user, '2026-06-15', ['Back_Squat' => F::sets(3, 5, 80.0), 'Plank' => [['seconds' => 45]]], ['activity_id' => $this->gym->id]);
    $body = bodyOf($session);
    $body['exercises'][0]['sets'][2]['reps'] = 4;
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()
        ->assertJsonPath('session.sentence', "Back Squat: 2x5 80 kg, 1x4 80 kg\nPlank: 1x45 s")->assertJsonPath('session.source', 'manual')->assertJsonPath('session.version', 2);
});

it('settles a sentence that waits, or waits for an answer, with sets written by hand', function (string $status) {
    $session = F::write($this->user, ['activity_id' => $this->gym->id, 'sentence' => 'nešto 3x5']);
    $session->update(['status' => $status, 'question' => $status === 'pending' ? null : 'Koja vežba?']);

    $r = $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => 1, 'exercises' => [item('Goblet_Squat', F::sets(3, 5, 24.0))]])->assertOk();
    $r->assertJsonPath('session.status', 'parsed')->assertJsonPath('session.question', null)->assertJsonPath('session.sentence', 'nešto 3x5')
        ->assertJsonPath('session.source', 'app')->assertJsonPath('cards.0.name', 'Goblet Squat')->assertJsonPath('caveats', []);
    $session->refresh();
    expect($session->parsed_by)->toBe('manual')->and($session->parsed_at)->not->toBeNull()->and($session->version)->toBe(2);
})->with(['pending', 'needs_input']);

it('answers the same write again as done, and an older one with 409 and the row as it is now', function () {
    $session = parsedSession();
    $body = bodyOf($session);
    // the exercise is new to the book, and twice in the body: one card once it is stored
    $body['exercises'][] = ['name' => 'Sled Pull', 'count' => 'distance', 'per_side' => false, 'sets' => [['distance_m' => 20, 'weight_kg' => 60.5]]];
    $body['exercises'][] = ['name' => 'sled pull', 'count' => 'distance', 'per_side' => false, 'sets' => [['distance_m' => 25]]];
    $url = "/api/v1/strength/sessions/{$session->id}/exercises";
    $done = $this->putJson($url, $body)->assertOk();
    $rows = fn () => [StrengthSet::query()->orderBy('id')->pluck('id')->all(), StrengthSessionExercise::query()->orderBy('id')->pluck('id')->all(), UserExercise::query()->count()];
    $before = $rows();

    $again = $this->putJson($url, $body)->assertOk();
    expect($again->json())->toBe($done->json())->and($rows())->toBe($before)->and($again->json('session.version'))->toBe($session->version + 1);

    $body['exercises'][0]['sets'][0]['reps'] = 6;
    $this->putJson($url, $body)->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('version', $session->version + 1)->assertJsonPath('current.id', $session->id);
    expect($rows())->toBe($before);
    // a different kind, RPE, side or order is a different session as well
    foreach ([['kind', 'dropset'], ['rpe', 8]] as [$field, $value]) {
        $other = $body;
        $other['exercises'][0]['sets'][0] = [$field => $value] + bodyOf($session)['exercises'][0]['sets'][0];
        $this->putJson($url, $other)->assertStatus(409);
    }
});

it('changes nothing when what it is sent is what it has', function () {
    $session = parsedSession();
    $lines = $session->exercises()->pluck('id')->all();
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", bodyOf($session))->assertOk()
        ->assertJsonPath('session.version', $session->version)->assertJsonPath('session.corrected_by_athlete', false);
    expect($session->exercises()->pluck('id')->all())->toBe($lines);
});

it('refuses a write from a screen that has not seen what the coach wrote since, and leaves the coach\'s sets', function () {
    $waiting = F::write($this->user, ['activity_id' => $this->gym->id, 'sentence' => "čučanj 2x5 80\nzgibovi 8"]);
    $url = "/api/v1/strength/sessions/{$waiting->id}";
    $parse = fn (array $answer) => UserScope::actingAs($this->user, fn () => (new SessionWriter($this->user))->applyParse($waiting, $answer));
    $refused = function (int $version, array $exercises, int $now) use ($url, $waiting) {
        $before = stored($waiting);
        $this->putJson("{$url}/exercises", ['version' => $version, 'exercises' => $exercises])->assertStatus(409)->assertJsonPath('code', 'stale')
            ->assertJsonPath('version', $now)->assertJsonPath('current.id', $waiting->id);
        $this->patchJson($url, ['version' => $version, 'sentence' => 'drugo'])->assertStatus(409)->assertJsonPath('code', 'stale');
        $this->deleteJson($url, ['version' => $version])->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('version', $now);
        expect(stored($waiting))->toBe($before)->and(StrengthSession::query()->count())->toBe(1);
    };
    $squat = ['line' => 'čučanj 2x5 80', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => F::sets(2, 5, 80.0)];

    // one line answered and a question for the other: the screen that shows the waiting sentence is behind
    $parse(['items' => [$squat], 'question' => 'Koliko zgibova?']);
    $refused(1, [item('Goblet_Squat', F::sets(1, 5, 24.0))], 2);

    // the question answered on another device: the lines this body names are gone, and it is stale, not wrong
    $asked = bodyOf($waiting);
    expect($asked['version'])->toBe(2);
    $parse(['items' => [$squat, ['line' => 'zgibovi 8', 'exercise' => 'Pullups', 'metric' => 'reps', 'basis' => 'text', 'sets' => [['reps' => 8]]]]]);
    expect($waiting->exercises()->whereKey($asked['exercises'][0]['line_ids'])->exists())->toBeFalse();
    $asked['exercises'][0]['sets'][0]['reps'] = 6;
    $refused(2, $asked['exercises'], 3);

    // read again, both go through
    $this->putJson("{$url}/exercises", ['version' => 3, 'exercises' => [item('Goblet_Squat', F::sets(1, 5, 24.0))]])->assertOk()->assertJsonPath('session.version', 4);
    $this->deleteJson($url, ['version' => 4])->assertNoContent();
});

it('keeps a line without sets, which no card shows, with its note', function () {
    $session = F::log($this->user, '2026-06-15', ['Plank' => [], 'Back_Squat' => F::sets(2, 5, 80.0), 'Pullups' => []], ['activity_id' => $this->gym->id]);
    [$plank, $squat, $pullups] = $session->exercises()->get()->all();
    $plank->update(['note' => 'laktovi']);
    $body = bodyOf($session);
    expect(array_column($body['exercises'], 'line_ids'))->toBe([[$squat->id]]);
    $body['exercises'][0]['sets'][1]['reps'] = 4;
    $body['exercises'][] = item('Goblet_Squat', F::sets(1, 10, 24.0));

    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()
        ->assertJsonPath('session.sentence', "Back Squat: 1x5 80 kg, 1x4 80 kg\nGoblet Squat: 1x10 24 kg\nPlank — laktovi\nPullups")
        ->assertJsonCount(2, 'cards')->assertJsonCount(4, 'exercises');
    expect(stored($session))->toBe([
        ['Back Squat', 'weight_reps', 'athlete', 'Back Squat: 1x5 80 kg, 1x4 80 kg', null, ['5 x 80', '4 x 80']],
        ['Goblet Squat', 'weight_reps', 'athlete', 'Goblet Squat: 1x10 24 kg', null, ['10 x 24']],
        ['Plank', 'time', 'athlete', 'Plank — laktovi', 'laktovi', []],
        ['Pullups', 'reps', 'athlete', 'Pullups', null, []],
    ])->and($session->exercises()->pluck('position')->all())->toBe([0, 1, 2, 3])
        ->and(array_slice($session->exercises()->pluck('id')->all(), 2))->toBe([$plank->id, $pullups->id]);

    // one the body names is an exercise like any other: written on, or gone with the ones it is put together with
    $body = bodyOf($session);
    $body['exercises'][0]['line_ids'][] = $pullups->id;
    $body['exercises'][1] = item('Plank', [['seconds' => 60]], 'time', false, ['line_ids' => [$plank->id]]);
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()
        ->assertJsonPath('session.sentence', "Back Squat: 1x5 80 kg, 1x4 80 kg\nPlank: 1x60 s — laktovi");
    expect($session->exercises()->pluck('id')->all())->toBe([$squat->id, $plank->id]);
});

it('keeps a line nobody resolved under its own name, whatever its letters', function () {
    $session = parsedSession();
    $line = $session->exercises()->firstOrFail();
    $line->update(['user_exercise_id' => null, 'name' => null, 'line' => 'neko čudo 3x10']);
    $line->sets()->update(['user_exercise_id' => null]);
    $body = bodyOf($session);
    expect($body['exercises'][0])->toMatchArray(['name' => 'neko čudo 3x10', 'line_ids' => [$line->id]]);
    $body['exercises'][0]['sets'][] = ['reps' => 1];

    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()->assertJsonPath('cards.0.name', 'neko čudo 3x10')
        ->assertJsonPath('cards.0.ref', null)->assertJsonPath('cards.0.totals.sets', 3);
    // sent again it is the same session, and a new name for it is an exercise like any other
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()->assertJsonPath('session.version', $session->version + 1);
    $body = bodyOf($session);
    $body['exercises'][0]['name'] = 'Odd Thing';
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $body)->assertOk()->assertJsonPath('cards.0.name', 'Odd Thing');
    expect(UserExercise::query()->where('name', 'Odd Thing')->exists())->toBeTrue();
});

it('refuses what it cannot store, by field, and leaves the session as it was', function () {
    $session = parsedSession();
    $before = stored($session);
    $good = item('Plank', [['seconds' => 60]], 'time');
    $refused = fn (array $exercises, array $extra = []) => $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", $extra + ['version' => $session->version, 'exercises' => $exercises])
        ->assertUnprocessable()->json('errors');

    expect($refused([]))->toBe(['exercises' => ['required']])
        ->and($refused([$good], ['version' => null]))->toBe(['version' => ['required']])
        ->and($refused(array_fill(0, 41, $good)))->toBe(['exercises' => ['too_big']])
        ->and($refused([item('Plank', array_fill(0, 61, ['seconds' => 5]), 'time')]))->toBe(['exercises.0.sets' => ['too_big']])
        ->and($refused([$good, item('Plank', [], 'time')]))->toBe(['exercises.1.sets' => ['required']])
        ->and($refused([array_diff_key($good, ['count' => 1, 'per_side' => 1])]))->toBe(['exercises.0.count' => ['required'], 'exercises.0.per_side' => ['required']])
        ->and($refused([['count' => 'steps'] + $good]))->toBe(['exercises.0.count' => ['invalid']])
        ->and($refused([$good, item('Pullups', [['reps' => 5], ['kind' => 'normal']])]))->toBe(['exercises.1.sets.1' => ['set_empty']])
        ->and($refused([item('Back_Squat', [['reps' => 5, 'weight_kg' => 0]])]))->toBe(['exercises.0.sets.0.weight_kg' => ['positive']])
        ->and($refused([$good, item('No_Such_Thing', [['reps' => 5]])]))->toBe(['exercises.1.exercise' => ['not_found']])
        ->and($refused([array_diff_key($good, ['exercise' => 1])]))->toBe(['exercises.0.exercise' => ['required']])
        ->and($refused([['name' => 'Čučanj na jednoj nozi'] + array_diff_key($good, ['exercise' => 1])]))->toBe(['exercises.0.name' => ['name_not_english']])
        ->and($refused([['line_ids' => [999999]] + $good]))->toBe(['exercises.0.line_ids.0' => ['not_found']]);

    // a line of another session of one's own is not this one's either
    $other = F::log($this->user, '2026-06-10', ['Plank' => [['seconds' => 30]]]);
    expect($refused([['line_ids' => [$session->exercises()->value('id'), $other->exercises()->value('id')]] + $good]))->toBe(['exercises.0.line_ids.1' => ['not_found']]);
    expect(stored($session))->toBe($before)->and(StrengthSession::query()->findOrFail($session->id)->version)->toBe($session->version)
        ->and(UserExercise::query()->where('key', 'Plank')->count())->toBe(1);
});

it('makes a session of exercises for an activity nobody wrote a sentence for', function () {
    $body = ['client_id' => F::uuid(), 'activity_id' => $this->gym->id, 'exercises' => [
        item('Back_Squat', [['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 80, 'rpe' => 8]]),
        item('Bulgarian_Split_Squat', [['reps' => 8, 'weight_kg' => 20]], 'reps', true),
    ]];
    $r = $this->postJson('/api/v1/strength/sessions', $body)->assertCreated()
        ->assertJsonPath('session.status', 'parsed')->assertJsonPath('session.manual', true)->assertJsonPath('session.local_date', '2026-06-15')
        ->assertJsonPath('session.sentence', "Back Squat: 1x5 40 kg (zagrevanje), 1x5 80 kg\nBulgarian Split Squat: 1x8/8 20 kg")
        ->assertJsonPath('cards.1.per_side', true)->assertJsonPath('cards.0.sets.1.rpe', 8);
    $this->postJson('/api/v1/strength/sessions', $body)->assertOk()->assertJsonPath('session.id', $r->json('session.id'))->assertJsonPath('written.created', false);
    expect(StrengthSession::query()->count())->toBe(1)->and(StrengthSet::query()->count())->toBe(3);

    $second = fn (array $exercises) => $this->postJson('/api/v1/strength/sessions', ['activity_id' => F::gym($this->user, '2026-06-14')->id, 'exercises' => $exercises])
        ->assertUnprocessable()->json('errors');
    expect($second([]))->toBe(['sentence' => ['required']])
        ->and($second([item('Plank', [['seconds' => 5]], 'time'), item('Nothing_Like_It', [['reps' => 1]])]))->toBe(['exercises.1.exercise' => ['not_found']])
        ->and(StrengthSession::query()->count())->toBe(1);
});

it('deletes a session with everything in it, and the activity can be written again', function () {
    $session = parsedSession();
    $photo = Photo::factory()->for($this->user)->create(['photoable_type' => $session->getMorphClass(), 'photoable_id' => $session->id]);
    $url = "/api/v1/strength/sessions/{$session->id}";
    $session->update(['version' => 3]);
    $this->deleteJson($url, ['version' => 2])->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('version', 3);
    $this->deleteJson($url, ['version' => 3])->assertNoContent();
    $this->deleteJson($url)->assertNotFound();

    expect(StrengthSession::query()->count())->toBe(0)->and(StrengthSessionExercise::query()->count())->toBe(0)->and(StrengthSet::query()->count())->toBe(0)
        // the book is the user's, not the session's
        ->and(UserExercise::query()->count())->toBe(2);
    $this->getJson("/api/v1/strength/activities/{$this->gym->id}")->assertOk()->assertJsonPath('session', null)->assertJsonPath('can_log', true);
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $this->gym->id, 'sentence' => 'opet'])->assertCreated();

    // its photo is let go by the hourly sweep
    $this->artisan('mp:photos-sweep')->assertSuccessful();
    expect($photo->refresh()->photoable_id)->toBeNull();

    $byDevice = F::log($this->user, '2026-06-10', ['Plank' => [['seconds' => 30]]], ['client_id' => $cid = F::uuid()]);
    $this->deleteJson("/api/v1/strength/sessions/{$cid}")->assertNoContent();
    expect(StrengthSession::query()->find($byDevice->id))->toBeNull();
});
