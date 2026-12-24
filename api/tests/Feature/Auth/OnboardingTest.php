<?php

use App\Actions\Users\CreateUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
| The first-run setup. users.onboarded_at is null on an account that has not been through it;
| the profile says so as `onboarded`, and POST /api/v1/user/onboarding stamps the moment once.
| Nothing in the API is gated on the flag: it only tells the app which screen to open on.
*/

uses(RefreshDatabase::class);

const ONBOARDING_MIGRATION = 'database/migrations/2026_12_23_230000_add_onboarded_at_to_users_table.php';

it('says in the profile whether the account has been through the first-run setup', function () {
    $new = User::factory()->firstRun()->create();
    $this->actingAs($new)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.onboarded', false);

    freshGuards();
    $used = User::factory()->create();
    $this->actingAs($used)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.onboarded', true);
});

it('starts a new account before the first-run setup', function () {
    $user = app(CreateUser::class)(['email' => 'new@example.test', 'password' => 'a synthetic chosen password']);

    expect($user->onboarded_at)->toBeNull()->and($user->isOnboarded())->toBeFalse();
    $this->actingAs($user)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.onboarded', false);
});

it('marks the first-run setup as done once, and answers the profile', function () {
    Carbon::setTestNow('2026-06-17 08:00:00');
    $user = User::factory()->firstRun()->create();

    $this->actingAs($user)->postJson('/api/v1/user/onboarding')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.onboarded', true);
    expect($user->refresh()->onboarded_at?->toDateTimeString())->toBe('2026-06-17 08:00:00');

    // a second call is the same answer and does not move the moment
    Carbon::setTestNow('2026-06-18 09:30:00');
    $this->postJson('/api/v1/user/onboarding')->assertOk()->assertJsonPath('data.onboarded', true);
    expect($user->refresh()->onboarded_at?->toDateTimeString())->toBe('2026-06-17 08:00:00');
});

it('marks only the caller, whatever the request names', function () {
    $user = User::factory()->firstRun()->create();
    $other = User::factory()->firstRun()->create();

    $this->actingAs($user)->postJson('/api/v1/user/onboarding?id='.$other->id, ['id' => $other->id, 'user_id' => $other->id])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);

    expect($user->refresh()->isOnboarded())->toBeTrue()
        ->and($other->refresh()->isOnboarded())->toBeFalse();
});

it('gates nothing on the flag: an account before the setup reads and writes as any other', function () {
    $user = User::factory()->firstRun()->create();

    $this->actingAs($user)->patchJson('/api/v1/user', ['name' => 'Ana'])->assertOk()->assertJsonPath('data.onboarded', false);
    $this->getJson('/api/v1/profile/about')->assertOk();
});

it('needs a signed-in user with a password of their own', function () {
    $this->postJson('/api/v1/user/onboarding')->assertUnauthorized();

    $temporary = User::factory()->firstRun()->create(['temporary_password_expires_at' => now()->addDay()]);
    $this->actingAs($temporary)->postJson('/api/v1/user/onboarding')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');
    expect($temporary->refresh()->isOnboarded())->toBeFalse();
});

it('is a named, throttled route', function () {
    $route = Route::getRoutes()->getByName('api.v1.user.onboarding.complete');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('api/v1/user/onboarding')
        ->and($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('auth:sanctum', 'throttle:30,1,user-onboarding');
});

it('counts an account as through the setup while the column has yet to arrive', function () {
    // an install being updated serves the new code before the migration has run
    $id = User::factory()->firstRun()->create()->id;
    (require base_path(ONBOARDING_MIGRATION))->down();
    $user = User::query()->findOrFail($id);

    $this->actingAs($user)->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.onboarded', true);
    $this->postJson('/api/v1/user/onboarding')->assertOk()->assertJsonPath('data.onboarded', true);
});

it('never takes an account made in this request for one that is through the setup', function () {
    $user = new User;
    expect($user->isOnboarded())->toBeFalse();

    // saved without naming the column and not read back
    $user->forceFill(['name' => 'Synthetic', 'email' => 'fresh@example.test', 'password' => 'a synthetic chosen password'])->save();
    expect($user->getAttributes())->not->toHaveKey('onboarded_at')
        ->and($user->isOnboarded())->toBeFalse()
        ->and($user->fresh()->isOnboarded())->toBeFalse();
});

it('marks every account that exists when the column arrives, and leaves later ones for the setup', function () {
    $migration = require base_path(ONBOARDING_MIGRATION);
    $migration->down();
    expect(Schema::hasColumn('users', 'onboarded_at'))->toBeFalse();

    // accounts from before the column: rows written without it
    $row = fn (string $email) => [
        'name' => 'Synthetic', 'email' => $email, 'password' => 'not a real hash',
        'locale' => 'sr', 'timezone' => 'UTC', 'week_start' => 'monday',
        'created_at' => now()->subYear(), 'updated_at' => now()->subYear(),
    ];
    DB::table('users')->insert([$row('first@example.test'), $row('second@example.test')]);

    Carbon::setTestNow('2026-06-17 08:00:00');
    $migration->up();

    expect(DB::table('users')->pluck('onboarded_at')->all())->toBe(['2026-06-17 08:00:00', '2026-06-17 08:00:00']);

    // an account made after it starts with nothing
    $later = app(CreateUser::class)(['email' => 'later@example.test', 'password' => 'a synthetic chosen password']);
    expect($later->onboarded_at)->toBeNull();
});
