<?php

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Training\Payloads\Context;
use App\Models\StrengthMax;
use App\Models\StrengthSession;
use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| Another user's strength rows do not exist for you: every read and every write on their ids (and
| their client ids) is a 404, a list never shows them, and nothing of theirs changes. A request
| without a session is a 401.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->owner = F::user();
    $this->other = F::user();

    $this->actingAs($this->owner);
    $this->gym = F::gym($this->owner, '2026-06-15');
    $r = $this->postJson('/api/v1/strength/sessions', [
        'client_id' => $this->cid = F::uuid(),
        'activity_id' => $this->gym->id,
        'exercises' => [['client_id' => $this->lineCid = F::uuid(), 'exercise' => 'Back_Squat',
            'sets' => [['client_id' => $this->setCid = F::uuid(), 'reps' => 5, 'weight_kg' => 100]]]],
    ])->assertCreated();
    $this->session = $r->json('session.id');
    $this->line = $r->json('exercises.0.id');
    $this->set = $r->json('exercises.0.sets.0.id');
    $this->book = $r->json('exercises.0.user_exercise_id');
    $m = $this->postJson('/api/v1/strength/maxes', ['client_id' => $this->maxCid = F::uuid(), 'exercise' => 'Back_Squat',
        'local_date' => '2026-06-10', 'weight_kg' => 120])->assertCreated();
    $this->max = $m->json('max.id');

    freshGuards();
    $this->actingAs($this->other);
});

it('answers 404 to every read of another user\'s rows', function () {
    foreach ([$this->session, $this->cid] as $ref) {
        $this->getJson("/api/v1/strength/sessions/{$ref}")->assertNotFound();
    }
    $this->getJson("/api/v1/strength/exercises/{$this->book}")->assertNotFound();
    $this->getJson("/api/v1/strength/activities/{$this->gym->id}")->assertNotFound();

    expect($this->getJson('/api/v1/strength/sessions')->assertOk()->json('total'))->toBe(0)
        ->and($this->getJson('/api/v1/strength/maxes')->assertOk()->json('cards'))->toBe([])
        ->and($this->getJson('/api/v1/strength/weeks')->assertOk()->json('totals.sessions'))->toBe(0);
    $search = $this->getJson('/api/v1/strength/exercises?q=squat')->assertOk()->json('results');
    expect(collect($search)->firstWhere('exercise_id', 'Back_Squat'))
        ->toMatchArray(['in_book' => false, 'sessions' => 0, 'user_exercise_id' => null, 'last' => null]);
    expect(ExerciseSearchPayload::resolve(Context::for($this->other), ['name' => 'Back Squat'])['exercise'])
        ->toMatchArray(['exercise_id' => 'Back_Squat', 'user_exercise_id' => null]);
});

it('answers 404 to every write on another user\'s rows and changes nothing', function () {
    foreach ([$this->session, $this->cid] as $ref) {
        $this->patchJson("/api/v1/strength/sessions/{$ref}", ['note' => 'x'])->assertNotFound();
        $this->postJson("/api/v1/strength/sessions/{$ref}/exercises", ['exercise' => 'Plank'])->assertNotFound();
        $this->postJson("/api/v1/strength/sessions/{$ref}/order", ['exercises' => [$this->line]])->assertNotFound();
        $this->deleteJson("/api/v1/strength/sessions/{$ref}")->assertNotFound();
    }
    foreach ([$this->line, $this->lineCid] as $ref) {
        $this->patchJson("/api/v1/strength/session-exercises/{$ref}", ['note' => 'x'])->assertNotFound();
        $this->postJson("/api/v1/strength/session-exercises/{$ref}/sets", ['reps' => 1])->assertNotFound();
        $this->postJson("/api/v1/strength/session-exercises/{$ref}/order", ['sets' => [$this->set]])->assertNotFound();
        $this->deleteJson("/api/v1/strength/session-exercises/{$ref}")->assertNotFound();
    }
    foreach ([$this->set, $this->setCid] as $ref) {
        $this->patchJson("/api/v1/strength/sets/{$ref}", ['reps' => 1])->assertNotFound();
        $this->deleteJson("/api/v1/strength/sets/{$ref}")->assertNotFound();
    }
    foreach ([$this->max, $this->maxCid] as $ref) {
        $this->patchJson("/api/v1/strength/maxes/{$ref}", ['weight_kg' => 1])->assertNotFound();
        $this->deleteJson("/api/v1/strength/maxes/{$ref}")->assertNotFound();
    }
    // the exercise book has no route to write to; its writer finds nothing of another user's either
    $theirs = UserExercise::query()->forUser($this->owner)->findOrFail($this->book);
    expect(fn () => (new LibraryWriter($this->other))->updateEntry($theirs, ['aliases' => ['x']]))->toThrow(ModelNotFoundException::class);

    // naming their rows inside a body of one's own write is refused too
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $this->gym->id, 'sentence' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'not_found');
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'exercises' => [['user_exercise_id' => $this->book, 'sets' => [['reps' => 1]]]]])
        ->assertUnprocessable()->assertJsonPath('errors.user_exercise_id.0', 'not_found');
    $this->postJson('/api/v1/strength/maxes', ['user_exercise_id' => $this->book, 'local_date' => '2026-06-10', 'weight_kg' => 50])
        ->assertUnprocessable();

    // their client ids are theirs: reusing one makes a row of one's own, it never returns theirs
    $mine = $this->postJson('/api/v1/strength/sessions', ['client_id' => $this->cid, 'local_date' => '2026-06-15', 'sentence' => 'x'])->assertCreated();
    expect($mine->json('session.id'))->not->toBe($this->session);

    expect(StrengthSession::query()->forUser($this->owner)->count())->toBe(1)
        ->and(StrengthSessionExercise::query()->forUser($this->owner)->value('note'))->toBeNull()
        ->and(StrengthSet::query()->forUser($this->owner)->value('reps'))->toBe(5)
        ->and(StrengthMax::query()->forUser($this->owner)->value('weight_kg'))->toEqual(120.0)
        ->and(UserExercise::query()->forUser($this->owner)->first()->aliases)->toBe([])
        ->and(StrengthSession::query()->forUser($this->owner)->value('note'))->toBeNull();
});

it('answers 401 without a session', function () {
    app('auth')->forgetGuards();
    $this->app['auth']->guard('web')->logout();
    $this->getJson('/api/v1/strength/sessions')->assertUnauthorized();
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-15', 'sentence' => 'x'])->assertUnauthorized();
});
