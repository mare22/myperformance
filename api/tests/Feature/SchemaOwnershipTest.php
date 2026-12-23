<?php

use App\Models\Activity;
use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ParseStatus;
use App\Models\JournalEntry;
use App\Models\Meal;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
| Every model holding one user's data: another user can neither load it (UserScope) nor be
| allowed to see or change it (its policy). The list is read from app/Models, so a new model is
| covered the moment it uses BelongsToUser.
*/

uses(RefreshDatabase::class);

/** @return list<class-string<Model>> */
function schemaOwnedModelClasses(): array
{
    $classes = [];
    foreach (glob(__DIR__.'/../../app/Models/*.php') as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (in_array(BelongsToUser::class, class_uses_recursive($class), true)) {
            $classes[] = $class;
        }
    }
    sort($classes);

    return $classes;
}

dataset('owned models', fn () => schemaOwnedModelClasses());

it('finds the user-owned models', function () {
    expect(schemaOwnedModelClasses())->toHaveCount(50); // every model with an owner: a new one changes this number
});

it('lets only the owner view, update and delete a row (policy)', function (string $class) {
    $row = $class::factory()->create();
    $owner = User::query()->findOrFail($row->user_id);
    $other = User::factory()->create();

    expect(Gate::getPolicyFor($class))->not->toBeNull();

    foreach (['view', 'update', 'delete'] as $ability) {
        expect(Gate::forUser($owner)->allows($ability, $row))->toBeTrue("owner {$ability}")
            ->and(Gate::forUser($other)->allows($ability, $row))->toBeFalse("other {$ability}");
    }
})->with('owned models');

it('hides a row from another signed-in user (scope)', function (string $class) {
    $row = $class::factory()->create();
    $owner = User::query()->findOrFail($row->user_id);
    $other = User::factory()->create();

    $this->actingAs($other);
    expect($class::query()->find($row->getKey()))->toBeNull()
        ->and($class::query()->count())->toBe(0)
        ->and($class::query()->whereKey($row->getKey())->exists())->toBeFalse();

    $this->actingAs($owner);
    expect($class::query()->find($row->getKey()))->not->toBeNull();
})->with('owned models');

it('fails closed when nobody is in context, and scopes explicitly when asked', function (string $class) {
    $row = $class::factory()->create();
    $owner = User::query()->findOrFail($row->user_id);
    $other = User::factory()->create();

    expect($class::query()->count())->toBe(0)
        ->and($class::forUser($owner)->whereKey($row->getKey())->exists())->toBeTrue()
        ->and($class::forUser($other)->whereKey($row->getKey())->exists())->toBeFalse()
        ->and($class::acrossUsers()->whereKey($row->getKey())->exists())->toBeTrue()
        ->and(UserScope::actingAs($owner, fn () => $class::query()->find($row->getKey())))->not->toBeNull()
        ->and(UserScope::actingAs($other, fn () => $class::query()->find($row->getKey())))->toBeNull()
        ->and($class::query()->count())->toBe(0);
})->with('owned models');

it('scopes queries to the user the API authenticated', function () {
    $user = User::factory()->withTwoFactor()->create();
    $mine = Activity::factory()->for($user)->create();
    Activity::factory()->create();

    Route::middleware(['api', 'auth:sanctum'])
        ->get('api/v1/schema-probe', fn () => ['ids' => Activity::query()->pluck('id')])
        ->name('schema.probe');

    $this->getJson('/api/v1/schema-probe')->assertUnauthorized();
    $this->actingAs($user)->getJson('/api/v1/schema-probe')->assertOk()->assertExactJson(['ids' => [$mine->id]]);
});

it('never takes user_id from mass assignment', function (string $class) {
    $model = new $class(['user_id' => 123456]);

    expect($model->user_id)->toBeNull();
})->with('owned models');

it('gives a new row the user in context', function () {
    $user = User::factory()->create();

    $entry = UserScope::actingAs($user, fn () => JournalEntry::query()->create([
        'local_date' => '2026-03-01',
        'type' => 'note',
        'note' => 'synthetic',
    ]));

    expect($entry->user_id)->toBe($user->id);

    $this->actingAs($user);
    $meal = Meal::query()->create(['local_date' => '2026-03-01', 'sentence' => 'synthetic']);
    expect($meal->user_id)->toBe($user->id)
        ->and($meal->fresh()->status)->toBe(ParseStatus::Pending);
});

it('restores the previous context after actingAs, also on an exception', function () {
    [$a, $b] = User::factory()->count(2)->create();

    UserScope::actingAs($a, function () use ($a, $b) {
        expect(UserScope::userId())->toBe($a->id);
        UserScope::actingAs($b, fn () => expect(UserScope::userId())->toBe($b->id));
        expect(UserScope::userId())->toBe($a->id);
    });

    expect(fn () => UserScope::actingAs($a, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
        ->and(UserScope::userId())->toBeNull();
});
