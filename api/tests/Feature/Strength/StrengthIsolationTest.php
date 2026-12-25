<?php

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Strength\Payloads\SessionListPayload;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Models\Scopes\UserScope;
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
| their client ids) is a 404, the payloads the coach reads hold nothing of theirs, and nothing of
| theirs changes. A request without a session is a 401.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->owner = F::user();
    $this->other = F::user();

    $this->gym = F::gym($this->owner, '2026-06-15');
    $session = F::write($this->owner, [
        'client_id' => $this->cid = F::uuid(),
        'activity_id' => $this->gym->id,
        'exercises' => [['exercise' => 'Back_Squat', 'sets' => [['reps' => 5, 'weight_kg' => 100]]]],
    ]);
    $this->session = $session->id;
    $this->book = F::entry($this->owner, 'Back_Squat');
    // and a sentence of theirs that waits, the one kind of session a request can rewrite
    $this->waitingGym = F::gym($this->owner, '2026-06-16');
    $this->waiting = F::write($this->owner, ['client_id' => $this->waitingCid = F::uuid(), 'activity_id' => $this->waitingGym->id, 'sentence' => 'plank 3x60'])->id;
    UserScope::actingAs($this->owner, fn () => (new LibraryWriter($this->owner))->createMax(['exercise' => 'Back_Squat', 'local_date' => '2026-06-10', 'weight_kg' => 120]));

    $this->actingAs($this->other);
});

it('answers 404 to every read of another user\'s rows', function () {
    $this->getJson("/api/v1/strength/activities/{$this->gym->id}")->assertNotFound();
    $this->getJson("/api/v1/strength/exercises/{$this->book}/progress")->assertNotFound();
    $overview = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect($overview->json('last_session'))->toBeNull()->and($overview->json('exercises'))->toBe([]);

    $ctx = Context::for($this->other);
    expect(SessionListPayload::build($ctx, [])['total'])->toBe(0)
        ->and(StrengthSession::query()->find($this->session))->toBeNull()
        ->and(UserExercise::query()->find($this->book))->toBeNull()
        ->and(MaxesPayload::build($ctx)['cards'])->toBe([])
        ->and(MaxesPayload::build($ctx)['coverage'])->toMatchArray(['sessions' => 0, 'maxes' => 0])
        ->and(WeeksPayload::build($ctx, [])['totals']['sessions'])->toBe(0);
    $search = ExerciseSearchPayload::search($ctx, ['q' => 'squat'])['results'];
    expect(collect($search)->firstWhere('exercise_id', 'Back_Squat'))
        ->toMatchArray(['in_book' => false, 'sessions' => 0, 'user_exercise_id' => null, 'last' => null]);
    expect(ExerciseSearchPayload::resolve($ctx, ['name' => 'Back Squat'])['exercise'])
        ->toMatchArray(['exercise_id' => 'Back_Squat', 'user_exercise_id' => null]);
});

it('answers 404 to every write on another user\'s rows and changes nothing', function () {
    $mine = F::gym($this->other, '2026-06-15');
    foreach ([$this->session, $this->cid, $this->waiting, $this->waitingCid] as $ref) {
        $this->patchJson("/api/v1/strength/sessions/{$ref}", ['sentence' => 'x'])->assertNotFound();
        $this->patchJson("/api/v1/strength/sessions/{$ref}", ['activity_id' => $mine->id])->assertNotFound();
    }
    $this->putJson('/api/v1/strength/muscles/pins', ['muscles' => ['chest']])->assertOk();
    // the exercise book has no route to write to; its writer finds nothing of another user's either
    $theirs = UserExercise::query()->forUser($this->owner)->findOrFail($this->book);
    expect(fn () => (new LibraryWriter($this->other))->updateEntry($theirs, ['aliases' => ['x']]))->toThrow(ModelNotFoundException::class);

    // naming their rows inside a body of one's own write is refused too
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $this->gym->id, 'sentence' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'not_found');
    $own = F::write($this->other, ['local_date' => '2026-06-14', 'sentence' => 'x']);
    $this->patchJson("/api/v1/strength/sessions/{$own->id}", ['activity_id' => $this->gym->id])
        ->assertUnprocessable()->assertJsonPath('errors.activity_id.0', 'not_found');
    expect(fn () => F::write($this->other, ['local_date' => '2026-06-15', 'exercises' => [['user_exercise_id' => $this->book, 'sets' => [['reps' => 1]]]]]))
        ->toThrow(fn (StrengthError $e) => expect($e->extra['errors'])->toBe(['user_exercise_id' => ['not_found']]));
    expect(fn () => (new LibraryWriter($this->other))->createMax(['user_exercise_id' => $this->book, 'local_date' => '2026-06-10', 'weight_kg' => 50]))
        ->toThrow(fn (StrengthError $e) => expect($e->status)->toBe(422));

    // their client ids are theirs: reusing one makes a row of one's own, it never returns theirs
    $made = $this->postJson('/api/v1/strength/sessions', ['client_id' => $this->cid, 'activity_id' => $mine->id, 'sentence' => 'x'])->assertCreated();
    expect($made->json('session.id'))->not->toBe($this->session);

    expect(StrengthSession::query()->forUser($this->owner)->count())->toBe(2)
        ->and(StrengthSession::query()->forUser($this->owner)->find($this->waiting)->sentence)->toBe('plank 3x60')
        ->and(StrengthSession::query()->forUser($this->owner)->find($this->session)->activity_id)->toBe($this->gym->id)
        ->and(StrengthSessionExercise::query()->forUser($this->owner)->count())->toBe(1)
        ->and(StrengthSet::query()->forUser($this->owner)->value('reps'))->toBe(5)
        ->and(StrengthMax::query()->forUser($this->owner)->value('weight_kg'))->toEqual(120.0)
        ->and(UserExercise::query()->forUser($this->owner)->first()->aliases)->toBe([])
        ->and($this->owner->refresh()->strength_pins)->toBeNull();
});

it('answers 401 without a session', function () {
    app('auth')->forgetGuards();
    $this->app['auth']->guard('web')->logout();
    $this->getJson('/api/v1/strength/overview')->assertUnauthorized();
    $this->getJson("/api/v1/strength/activities/{$this->gym->id}")->assertUnauthorized();
    $this->postJson('/api/v1/strength/sessions', ['activity_id' => $this->gym->id, 'sentence' => 'x'])->assertUnauthorized();
    $this->patchJson("/api/v1/strength/sessions/{$this->session}", ['sentence' => 'x'])->assertUnauthorized();
});
