<?php

use App\Auth\SessionGuard;
use App\Http\Middleware\LimitNewSessions;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| Hardening: the database role, /up, every route named, the login password as a password
| confirmation, the __Host- remember-me cookie, login limits that count failures only, and one
| budget for new sessions on every route.
*/

const SPA_REFERER = ['Referer' => 'https://app.example.test/'];

/** @return Collection<int, RoutingRoute> */
function allRoutes(): Collection
{
    return collect(Route::getRoutes()->getRoutes());
}

// --- Postgres -----------------------------------------------------------------------------

it('connects to Postgres as its own role, which is no superuser and owns the schema', function () {
    $role = DB::selectOne('select rolname, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->rolsuper)->toBeFalse()
        ->and($role->rolcreatedb)->toBeFalse()
        ->and($role->rolcreaterole)->toBeFalse()
        ->and($role->rolreplication)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse();

    expect(DB::scalar("select pg_get_userbyid(nspowner) from pg_namespace where nspname = 'public'"))->toBe($role->rolname)
        ->and(DB::scalar("select pg_get_userbyid(relowner) from pg_class where relname = 'users' and relnamespace = 'public'::regnamespace"))->toBe($role->rolname);
});

// --- Routes -------------------------------------------------------------------------------

it('serves no framework /up page: the health check is GET /api/v1/health', function () {
    $this->get('/up')->assertNotFound();
    expect(allRoutes()->map->uri()->all())->not->toContain('up');

    $this->getJson('/api/v1/health')->assertOk()->assertJsonStructure(['ok', 'app', 'db', 'redis']);
});

it('names every route, since the password-change gate allows routes by name', function () {
    $unnamed = allRoutes()
        ->filter(fn (RoutingRoute $route) => $route->getName() === null)
        ->map(fn (RoutingRoute $route) => implode('|', $route->methods()).' '.$route->uri())
        ->values();

    expect($unnamed->all())->toBe([]);
});

// --- Password confirmation ---------------------------------------------------------------

it('does not count signing in as a password confirmation, and lets a typed one time out', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->withHeaders(SPA_REFERER);
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp())->assertNoContent();

    // a route behind Fortify's password.confirm: shut right after the sign-in...
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertStatus(423);

    // ...open once the password is typed again...
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk();

    // ...and shut again once auth.password_timeout has passed
    $this->travel((int) config('auth.password_timeout') + 60)->seconds();
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertStatus(423);
});

// --- Remember me --------------------------------------------------------------------------

it('names the remember-me cookie with the __Host- prefix: Secure, Path=/, no Domain', function () {
    $user = User::factory()->create();

    $response = login($user, remember: true)->assertOk();

    expect(auth()->guard('web'))->toBeInstanceOf(SessionGuard::class)
        ->and(auth()->guard('web')->getRecallerName())->toBe('__Host-mp_remember_web');

    $cookie = $response->getCookie('__Host-mp_remember_web', decrypt: false);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(89)->getTimestamp());

    // Laravel's own cookie name is not used.
    $remember = collect($response->headers->getCookies())->filter(fn ($c) => str_starts_with($c->getName(), 'remember_'));
    expect($remember)->toBeEmpty();
});

it('signs a remembered browser in again from the __Host- cookie, and deletes it at logout', function () {
    $user = User::factory()->create();
    $remember = login($user, remember: true)->assertOk()->getCookie('__Host-mp_remember_web');

    // A new browser session: no session, only the remember-me cookie.
    app('session')->driver()->flush();
    freshGuards();
    $this->withCredentials()->withCookie('__Host-mp_remember_web', $remember->getValue());

    $this->getJson('/api/v1/user', SPA_REFERER)->assertOk()->assertJsonPath('data.id', $user->id);

    $deleted = $this->postJson('/api/v1/logout', [], SPA_REFERER)->getCookie('__Host-mp_remember_web', decrypt: false);
    expect($deleted)->not->toBeNull()
        ->and($deleted->getExpiresTime())->toBeLessThan(now()->getTimestamp())
        ->and($deleted->isSecure())->toBeTrue()
        ->and($deleted->getPath())->toBe('/')
        ->and($deleted->getDomain())->toBeNull();
});

it('keeps the session key Laravel uses, so the guard swap signed nobody out', function () {
    expect(auth()->guard('web')->getName())->toBe('login_web_'.sha1(Illuminate\Auth\SessionGuard::class));
});

// --- Login limits -------------------------------------------------------------------------

it('never locks an account for signing in often: only failures count', function () {
    $user = User::factory()->create();

    foreach (range(1, 35) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"]);
        login($user)->assertOk();
        $this->postJson('/api/v1/logout')->assertNoContent();
        freshGuards();
    }
});

it('gives back a right password that leads to the two-factor challenge, but not a wrong one', function () {
    $user = User::factory()->withTwoFactor()->create();

    foreach (range(1, 8) as $_) {
        login($user)->assertOk()->assertJson(['two_factor' => true]);
    }

    foreach (range(1, 5) as $_) {
        login($user, 'wrong password')->assertUnprocessable();
    }
    login($user)->assertTooManyRequests()->assertHeader('Retry-After');

    // A refused attempt is not counted either: a minute later the address is free again.
    $this->travel(61)->seconds();
    login($user)->assertOk()->assertJson(['two_factor' => true]);
});

// --- New sessions -------------------------------------------------------------------------

it('starts every session through LimitNewSessions, in the web group and in Sanctum alike', function () {
    expect(app(StartSession::class))->toBeInstanceOf(LimitNewSessions::class);
});

it('lets one address start 30 new sessions a minute, then answers 429 and makes none', function () {
    $cookie = config('session.cookie');

    foreach (range(1, 30) as $_) {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
    }

    $refused = $this->get('/sanctum/csrf-cookie')->assertTooManyRequests()->assertHeader('Retry-After');
    expect($refused->getCookie($cookie, decrypt: false))->toBeNull();

    // A forged session cookie (it does not decrypt) is no session.
    $this->withUnencryptedCookie($cookie, str_repeat('a', 40))->get('/sanctum/csrf-cookie')->assertTooManyRequests();
    $this->unencryptedCookies = [];

    // A session the app issued is not a new one.
    $this->withCookie($cookie, str_repeat('b', 40))->get('/sanctum/csrf-cookie')->assertNoContent();
    $this->defaultCookies = [];

    // Another address has its own budget, and a minute later this one is back.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->get('/sanctum/csrf-cookie')->assertNoContent();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->travel(61)->seconds();
    $this->get('/sanctum/csrf-cookie')->assertNoContent();
});

it('counts sessions the stateful API starts, and nothing for requests without a session', function () {
    config(['session.new_per_minute' => 1]);

    // Not from the SPA: no session, nothing counted.
    $this->getJson('/api/v1/health')->assertOk();
    $this->getJson('/api/v1/health')->assertOk();

    // From the SPA (Referer): a session each time, counted on the same budget as the web routes.
    $this->getJson('/api/v1/health', SPA_REFERER)->assertOk();
    $this->getJson('/api/v1/health', SPA_REFERER)->assertTooManyRequests();
    $this->get('/sanctum/csrf-cookie')->assertTooManyRequests();
});
