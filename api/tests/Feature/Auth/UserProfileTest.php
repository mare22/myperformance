<?php

use App\Jobs\DeriveDailyLoadJob;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('returns the profile with its defaults', function () {
    $user = User::factory()->withTwoFactor()->create(['name' => 'Ana', 'email' => 'ana@example.test']);

    $this->actingAs($user)->getJson('/api/v1/user')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $user->id,
            'name' => 'Ana',
            'email' => 'ana@example.test',
            'locale' => 'sr',
            'timezone' => 'Europe/Belgrade',
            'week_start' => 'monday',
            'two_factor_enabled' => true,
            'password_change_required' => false,
            'onboarded' => true,
        ]]);
});

it('answers with the caller\'s own profile whatever id the request names', function () {
    $user = User::factory()->withTwoFactor()->create();
    $other = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)->getJson('/api/v1/user?id='.$other->id)->assertOk()->assertJsonPath('data.id', $user->id);
    $this->patchJson('/api/v1/user', ['id' => $other->id, 'user_id' => $other->id, 'name' => 'Promenjeno'])->assertOk()->assertJsonPath('data.id', $user->id);

    expect($other->refresh()->name)->not->toBe('Promenjeno')->and($user->refresh()->name)->toBe('Promenjeno');
});

it('never exposes the password, 2FA secret or recovery codes', function () {
    $user = User::factory()->withTwoFactor()->create();

    $body = $this->actingAs($user)->getJson('/api/v1/user')->getContent();

    expect($body)->not->toContain('"password"')->not->toContain('$2y$')->not->toContain($user->password)
        ->not->toContain('two_factor_secret')->not->toContain('recovery')->not->toContain('remember_token');
    expect(array_keys(json_decode($body, true)['data']))->not->toContain('password');
});

it('updates name, locale, timezone and week start', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)->patchJson('/api/v1/user', [
        'name' => '  Ana Runner ',
        'locale' => 'en',
        'timezone' => 'America/New_York',
        'week_start' => 'sunday',
    ])->assertOk()
        ->assertJsonPath('data.name', 'Ana Runner')
        ->assertJsonPath('data.locale', 'en')
        ->assertJsonPath('data.timezone', 'America/New_York')
        ->assertJsonPath('data.week_start', 'sunday');

    expect($user->refresh())
        ->locale->value->toBe('en')
        ->week_start->value->toBe('sunday');
});

it('takes a time zone by any name PHP knows, the older ones a browser lists included', function (string $zone) {
    $user = User::factory()->create();

    $this->actingAs($user)->patchJson('/api/v1/user', ['timezone' => $zone])->assertOk()->assertJsonPath('data.timezone', $zone);

    expect($user->refresh()->timezone)->toBe($zone);
})->with(['UTC', 'Asia/Kolkata', 'Asia/Calcutta', 'Europe/Kiev', 'America/Argentina/Buenos_Aires']);

it('moves today with the time zone at once, for this account only', function () {
    Carbon::setTestNow('2026-03-10 23:30:00'); // UTC: the 10th in New York, the 11th in Belgrade and in Tokyo
    $user = User::factory()->create(['timezone' => 'America/New_York']);
    $other = User::factory()->create(['timezone' => 'America/New_York']);

    $this->actingAs($user)->getJson('/api/v1/nutrition/diary')->assertOk()->assertJsonPath('today', '2026-03-10');

    $this->patchJson('/api/v1/user', ['timezone' => 'Asia/Tokyo'])->assertOk();
    $this->getJson('/api/v1/nutrition/diary')->assertOk()->assertJsonPath('today', '2026-03-11')->assertJsonPath('timezone', 'Asia/Tokyo');

    expect($other->refresh()->timezone)->toBe('America/New_York');
    $this->actingAs($other)->getJson('/api/v1/nutrition/diary')->assertOk()->assertJsonPath('today', '2026-03-10');
});

it('rebuilds the load curve up to the new today when the time zone changes, and only then', function () {
    Bus::fake([DeriveDailyLoadJob::class]);
    $user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    User::factory()->create(['timezone' => 'Europe/Belgrade']);

    $this->actingAs($user)->patchJson('/api/v1/user', ['timezone' => 'Europe/Belgrade', 'locale' => 'en', 'week_start' => 'sunday'])->assertOk();
    Bus::assertNotDispatched(DeriveDailyLoadJob::class);

    $this->patchJson('/api/v1/user', ['timezone' => 'Asia/Tokyo'])->assertOk();
    Bus::assertDispatchedTimes(DeriveDailyLoadJob::class, 1);
    Bus::assertDispatched(DeriveDailyLoadJob::class, fn (DeriveDailyLoadJob $job) => $job->userId === $user->id);
});

it('keeps the new time zone when the queue cannot take the rebuild', function () {
    Exceptions::fake();
    // the real path of a dispatch, with a queue that is down (a faked bus would hide it)
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('the queue is down'));
    $user = User::factory()->create(['timezone' => 'Europe/Belgrade']);

    $this->actingAs($user)->patchJson('/api/v1/user', ['timezone' => 'Asia/Tokyo'])
        ->assertOk()
        ->assertJsonPath('data.timezone', 'Asia/Tokyo');

    expect($user->refresh()->timezone)->toBe('Asia/Tokyo');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'the queue is down');
});

it('changes only the fields sent', function () {
    $user = User::factory()->withTwoFactor()->create(['name' => 'Ana']);

    $this->actingAs($user)->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();

    expect($user->refresh()->name)->toBe('Ana');
});

it('rejects unknown values', function (array $body, string $field) {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)->patchJson('/api/v1/user', $body)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'locale' => [['locale' => 'de'], 'locale'],
    'timezone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
    'an offset instead of a zone' => [['timezone' => '+02:00'], 'timezone'],
    'an empty timezone' => [['timezone' => ''], 'timezone'],
    'week start' => [['week_start' => 'someday'], 'week_start'],
    'empty name' => [['name' => '   '], 'name'],
]);

it('ignores attempts to change email, password or two-factor through the profile', function () {
    $user = User::factory()->withTwoFactor()->create(['email' => 'ana@example.test']);
    $hash = $user->password;

    $this->actingAs($user)->patchJson('/api/v1/user', [
        'email' => 'evil@example.test', 'password' => 'x', 'two_factor_confirmed_at' => null, 'session_epoch' => 7,
    ])->assertOk();

    expect($user->refresh())
        ->email->toBe('ana@example.test')
        ->password->toBe($hash)
        ->session_epoch->toBe(0)
        ->and($user->hasConfirmedTwoFactor())->toBeTrue();
});

it('changes the password with the current one', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)->putJson('/api/v1/user/password', [
        'current_password' => 'wrong',
        'password' => 'a brand new password',
        'password_confirmation' => 'a brand new password',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

    $this->putJson('/api/v1/user/password', [
        'current_password' => UserFactory::PASSWORD,
        'password' => 'short',
        'password_confirmation' => 'short',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');

    $this->putJson('/api/v1/user/password', [
        'current_password' => UserFactory::PASSWORD,
        'password' => 'a brand new password',
        'password_confirmation' => 'a brand new password',
    ])->assertOk();

    expect(Hash::check('a brand new password', $user->refresh()->password))->toBeTrue();
});

it('keeps this device signed in after a password change and signs the others out', function () {
    $user = User::factory()->withTwoFactor()->create();
    $oldToken = $user->remember_token;
    $spa = ['Referer' => 'https://app.example.test/settings'];

    login($user, remember: true)->assertOk();
    $this->postJson('/api/v1/two-factor-challenge', ['code' => totp()])->assertNoContent();
    $this->getJson('/api/v1/user', $spa)->assertOk();

    $this->putJson('/api/v1/user/password', [
        'current_password' => UserFactory::PASSWORD,
        'password' => 'a brand new password',
        'password_confirmation' => 'a brand new password',
    ])->assertOk();

    $user->refresh();
    expect($user->remember_token)->not->toBe($oldToken)
        ->and(session('password_hash_web'))->toBe(auth()->guard('web')->hashPasswordForCookie($user->password));

    // The next request from this device passes Sanctum's session check.
    freshGuards();
    $this->getJson('/api/v1/user', $spa)->assertOk();

    // A device whose session still carries the old password hash is signed out.
    freshGuards();
    $this->withSession(['password_hash_web' => auth()->guard('web')->hashPasswordForCookie('the old hash')])
        ->getJson('/api/v1/user', $spa)->assertUnauthorized();

    // ...on Fortify's routes too, even with a password confirmation from before the change: no
    // recovery codes, no 2FA secret, no switching 2FA off.
    foreach ([
        ['GET', '/api/v1/user/two-factor-recovery-codes'],
        ['GET', '/api/v1/user/two-factor-secret-key'],
        ['DELETE', '/api/v1/user/two-factor-authentication'],
    ] as [$method, $uri]) {
        freshGuards();
        $this->actingAs($user)->withSession([
            'password_hash_web' => auth()->guard('web')->hashPasswordForCookie('the old hash'),
            'auth.password_confirmed_at' => time(),
        ])->json($method, $uri, [], $spa)->assertUnauthorized();
    }
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});
