<?php

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The exercise picker: the catalogue and the user's book, by English name, Serbian gloss and
| alias, diacritics folded both ways; the user's trained movements first, each with its last
| session's sets for prefilling. Exact resolution: book first, then the catalogue, never the gloss,
| two candidates means neither.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

it('finds a movement by its Serbian gloss or alias with or without diacritics', function () {
    F::book($this->user, $this->cat['Back_Squat'], ['čučanj', 'cucke']);
    foreach (['cucanj', 'čučanj', 'CUČANJ', 'zadnji cuc', 'cucke'] as $q) {
        $hit = $this->getJson('/api/v1/strength/exercises?q='.urlencode($q))->assertOk()->json('results.0');
        expect($hit['exercise_id'])->toBe('Back_Squat', $q);
    }
    $byGloss = collect($this->getJson('/api/v1/strength/exercises?q=bugarski')->json('results'))->pluck('exercise_id');
    expect($byGloss)->toContain('Bulgarian_Split_Squat');
    $hit = $this->getJson('/api/v1/strength/exercises?q=farmer')->json('results.0');
    expect($hit['exercise_id'])->toBe('Farmers_Walk')->and($hit['matched']['field'])->toBe('name');
});

it('ranks the user\'s trained movements first and carries their last sets', function () {
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-10', 'exercises' => [
        ['exercise' => 'Goblet_Squat', 'sets' => [['reps' => 10, 'weight_kg' => 20]]],
    ]])->assertCreated();
    $this->postJson('/api/v1/strength/sessions', ['local_date' => '2026-06-14', 'exercises' => [
        ['exercise' => 'Goblet_Squat', 'sets' => [['reps' => 12, 'weight_kg' => 24], ['reps' => 12, 'weight_kg' => 24]]],
    ]])->assertCreated();

    $results = $this->getJson('/api/v1/strength/exercises?q=squat')->assertOk()->json('results');
    expect($results[0]['exercise_id'])->toBe('Goblet_Squat')
        ->and($results[0]['sessions'])->toBe(2)
        ->and($results[0]['last']['local_date'])->toBe('2026-06-14')
        ->and($results[0]['last']['sets'])->toHaveCount(2)
        ->and($results[0]['last']['sets'][0])->toMatchArray(['reps' => 12, 'weight_kg' => 24]);
    $none = collect($results)->firstWhere('exercise_id', 'Back_Squat');
    expect($none['last'])->toBeNull()->and($none['in_book'])->toBeFalse();

    $recent = $this->getJson('/api/v1/strength/exercises')->assertOk()->json('results');
    expect(collect($recent)->pluck('exercise_id')->all())->toBe(['Goblet_Squat']);
});

it('resolves a typed name exactly: book first, then the catalogue, never the gloss or a part', function () {
    $resolve = fn (string $name) => ExerciseSearchPayload::resolve(Context::for($this->user), ['name' => $name]);
    F::book($this->user, $this->cat['Back_Squat'], ['čučanj']);
    $r = $resolve('Cucanj');
    expect($r['state'])->toBe('resolved')->and($r['exercise']['exercise_id'])->toBe('Back_Squat');

    expect($resolve("farmer's walk")['exercise']['exercise_id'])->toBe('Farmers_Walk')
        ->and($resolve('bugarski cucanj')['state'])->toBe('none')  // the gloss never resolves
        ->and($resolve('squat')['state'])->toBe('none');           // nor a part

    // two book entries answering to one word: neither
    [, $created] = (new LibraryWriter($this->user))->createEntry(['exercise' => 'Goblet_Squat']);
    expect($created)->toBeTrue();
    $goblet = UserExercise::query()->where('key', 'Goblet_Squat')->first();
    $goblet->update(['aliases' => ['ćuče']]);
    UserExercise::query()->where('key', 'Back_Squat')->first()->update(['aliases' => ['čučanj', 'cuce']]);
    $a = $resolve('cuce');
    expect($a['state'])->toBe('ambiguous')->and($a['candidates'])->toHaveCount(2);
});

it('keeps the exercise book: aliases in any language, English names, no alias two movements answer to', function () {
    $book = new LibraryWriter($this->user);
    $refused = function (Closure $write): array {
        try {
            $write();
        } catch (StrengthError $e) {
            return [$e->status, $e->extra['errors'] ?? null];
        }

        return [200, null];
    };

    [$e, $created] = $book->createEntry(['exercise' => 'Back_Squat', 'aliases' => ['čučanj', 'Čučanj', 'squat']]);
    expect($created)->toBeTrue()->and($e->aliases)->toBe(['čučanj', 'squat'])->and($e->name)->toBe('Back Squat');

    [$own, $created] = $book->createEntry(['client_id' => $cid = F::uuid(), 'name' => 'Sled Push', 'metric' => 'distance',
        'primary_muscles' => ['quadriceps'], 'aliases' => ['sanke']]);
    expect($created)->toBeTrue()->and($own->exercise_id)->toBeNull()->and($own->primary_muscles)->toBe(['quadriceps']);
    [$again, $created] = $book->createEntry(['client_id' => $cid, 'name' => 'Sled Push']);
    expect($created)->toBeFalse()->and($again->id)->toBe($own->id);

    expect($refused(fn () => $book->updateEntry($e, ['aliases' => ['sanke']])))->toBe([422, ['aliases' => ['alias_taken']]])
        ->and($refused(fn () => $book->updateEntry($e, ['name' => 'My Squat'])))->toBe([422, ['name' => ['name_is_catalogue']]]);
    [, $created] = $book->createEntry(['name' => 'Iskorak u stranu', 'aliases' => []]);
    expect($created)->toBeTrue()
        ->and($refused(fn () => $book->createEntry(['name' => 'Čučanj na jednoj nozi'])))->toBe([422, ['name' => ['name_not_english']]]);
    $edited = $book->updateEntry($e, ['aliases' => ['zadnji', 'čučanj'], 'version' => 1]);
    expect($edited->aliases)->toBe(['zadnji', 'čučanj'])->and($edited->version)->toBe(2);
});
