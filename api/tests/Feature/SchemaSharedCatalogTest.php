<?php

use App\Models\Enums\FoodSource;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\User;
use App\Models\UserExercise;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
| Foods and portions are a shared catalogue (user_id null) plus each user's own rows; the exercise
| catalogue is global. A user's own food is as private as any other user data.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->other = User::factory()->create();
    $this->shared = Food::factory()->shared()->create();
    $this->own = Food::factory()->for($this->owner)->create();
});

it('shows the shared catalogue to everyone and own foods only to their owner', function () {
    $this->actingAs($this->owner);
    expect(Food::query()->pluck('id')->sort()->values()->all())->toBe([$this->shared->id, $this->own->id]);

    $this->actingAs($this->other);
    expect(Food::query()->pluck('id')->all())->toBe([$this->shared->id])
        ->and(Food::query()->find($this->own->id))->toBeNull();
});

it('shows only the shared catalogue when nobody is in context', function () {
    expect(Food::query()->pluck('id')->all())->toBe([$this->shared->id])
        ->and(Food::ownedBy($this->owner)->pluck('id')->all())->toBe([$this->own->id])
        ->and(Food::visibleTo($this->owner)->count())->toBe(2)
        ->and(Food::shared()->count())->toBe(1)
        ->and(Food::acrossUsers()->count())->toBe(2);
});

it('lets the owner change an own food, and no signed-in user the shared catalogue or another user\'s food', function () {
    expect(Gate::forUser($this->other)->allows('view', $this->own))->toBeFalse()
        ->and(Gate::forUser($this->other)->allows('update', $this->own))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('update', $this->own))->toBeTrue()
        ->and(Gate::forUser($this->owner)->allows('delete', $this->own))->toBeTrue()
        ->and(Gate::forUser($this->other)->allows('view', $this->shared))->toBeTrue()
        ->and(Gate::forUser($this->other)->allows('update', $this->shared))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('update', $this->shared))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('delete', $this->shared))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('createShared', Food::class))->toBeFalse();
});

it('keeps a user portion on a shared food private to that user', function () {
    $mine = FoodPortion::factory()->for($this->shared)->state(['user_id' => $this->owner->id])->create();
    $sharedPortion = FoodPortion::factory()->for($this->shared)->create();

    expect($sharedPortion->user_id)->toBeNull();

    $this->actingAs($this->other);
    expect(FoodPortion::query()->pluck('id')->all())->toBe([$sharedPortion->id])
        ->and(Gate::forUser($this->other)->allows('view', $mine))->toBeFalse();

    $this->actingAs($this->owner);
    expect(FoodPortion::query()->count())->toBe(2);
});

it('ranks sources in the database: athlete > label > web > estimate', function () {
    $ranks = collect(['athlete', 'label', 'web', 'estimate'])
        ->map(fn ($source) => Food::factory()->shared()->create(['source' => $source])->fresh()->source_rank)
        ->all();

    expect($ranks)->toBe([3, 2, 1, 0])
        ->and(FoodSource::Label->outranks(FoodSource::Web))->toBeTrue();
});

it('keeps food keys unique per owner and in the shared catalogue', function () {
    Food::factory()->for($this->other)->create(['key' => $this->own->key]);

    expect(fn () => DB::transaction(fn () => Food::factory()->for($this->owner)->create(['key' => $this->own->key])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => Food::factory()->shared()->create(['key' => $this->shared->key])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('reads the exercise catalogue for everyone and lets no signed-in user change it', function () {
    $exercise = Exercise::factory()->create();

    expect(Exercise::query()->find($exercise->id))->not->toBeNull()
        ->and(Gate::forUser($this->other)->allows('view', $exercise))->toBeTrue()
        ->and(Gate::forUser($this->other)->allows('update', $exercise))->toBeFalse()
        ->and(Gate::forUser($this->other)->allows('delete', $exercise))->toBeFalse()
        ->and(Gate::forUser($this->other)->allows('create', Exercise::class))->toBeFalse()
        ->and($exercise->getRouteKey())->toBe($exercise->slug);
});

it('keeps a user exercise book private while it links the shared catalogue', function () {
    $book = UserExercise::factory()->for($this->owner)->create();

    $this->actingAs($this->other);
    expect(UserExercise::query()->find($book->id))->toBeNull()
        ->and(Exercise::query()->find($book->exercise_id))->not->toBeNull();
});
