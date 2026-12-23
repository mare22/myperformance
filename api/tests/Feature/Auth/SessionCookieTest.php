<?php

use App\Http\Middleware\ValidateCsrfToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

uses(RefreshDatabase::class);

/**
 * Evaluates a config file the way an install at $appUrl does: APP_ENV=production, that APP_URL,
 * and none of the SESSION_* or Sanctum overrides set, so the file's own defaults are what is
 * tested.
 *
 * @return array<string, mixed>
 */
function installConfig(string $file, string $appUrl): array
{
    $overrides = ['APP_ENV' => 'production', 'APP_URL' => $appUrl];
    foreach ([
        'SESSION_DRIVER', 'SESSION_COOKIE', 'SESSION_LIFETIME', 'SESSION_SIGNED_IN_LIFETIME', 'SESSION_ANONYMOUS_LIFETIME',
        'SESSION_SECURE_COOKIE', 'SESSION_HTTP_ONLY', 'SESSION_SAME_SITE', 'SESSION_EXPIRE_ON_CLOSE', 'SESSION_DOMAIN', 'SESSION_PATH',
        'SANCTUM_STATEFUL_DOMAINS',
    ] as $name) {
        $overrides[$name] = null;
    }

    $saved = [];
    foreach ($overrides as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($value !== null) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }
    }
    $url = config('app.url');
    config(['app.url' => $appUrl]);

    try {
        return require base_path("config/{$file}.php");
    } finally {
        config(['app.url' => $url]);
        foreach ($saved as $name => [$server, $env, $put]) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($put !== false) {
                putenv("{$name}={$put}");
            }
        }
    }
}

/** @return array<string, mixed> config/session.php of an install served over https */
function productionSessionConfig(): array
{
    return installConfig('session', 'https://app.example.test');
}

/** @return array<string, mixed> config/session.php of an install on plain http (a local one) */
function localSessionConfig(): array
{
    return installConfig('session', 'http://localhost:8095');
}

function sessionCookie(TestResponse $response): Cookie
{
    $cookie = $response->getCookie(config('session.cookie'), decrypt: false);
    expect($cookie)->not->toBeNull();

    return $cookie;
}

it('defaults to secure, http-only, SameSite=lax, 90-day sessions in production', function () {
    $config = productionSessionConfig();

    expect($config['secure'])->toBeTrue()
        ->and($config['http_only'])->toBeTrue()
        ->and($config['same_site'])->toBe('lax')
        ->and($config['lifetime'])->toBe(60 * 24 * 90)
        ->and($config['expire_on_close'])->toBeFalse()
        ->and($config['domain'])->toBeNull();
});

it('keeps sessions nobody is signed in to for 15 minutes, and unremembered ones for 12 hours', function () {
    $config = productionSessionConfig();

    expect($config['driver'])->toBe('redis-tiered')
        ->and($config['anonymous_lifetime'])->toBe(15)
        ->and($config['signed_in_lifetime'])->toBe(12 * 60);
});

it('names the session cookie with the __Host- prefix, which no other host can set or shadow', function () {
    $config = productionSessionConfig();

    // What browsers demand of a __Host- cookie: Secure, Path=/, no Domain.
    expect($config['cookie'])->toBe('__Host-mp_session')
        ->and($config['secure'])->toBeTrue()
        ->and($config['path'])->toBe('/')
        ->and($config['domain'])->toBeNull();
});

it('names the cookies plainly and without Secure when the app is served over plain http', function () {
    $config = localSessionConfig();

    // A browser may drop a Secure or __Host- cookie on http: a local install would never sign in.
    expect($config['cookie'])->toBe('mp_session')
        ->and($config['xsrf_cookie'])->toBe('XSRF-TOKEN')
        ->and($config['remember_cookie'])->toBe('mp_remember_')
        ->and($config['secure'])->toBeFalse()
        ->and($config['http_only'])->toBeTrue()
        ->and($config['same_site'])->toBe('lax')
        ->and($config['path'])->toBe('/')
        ->and($config['domain'])->toBeNull();

    $https = productionSessionConfig();
    expect($https['xsrf_cookie'])->toBe('__Host-XSRF-TOKEN')
        ->and($https['remember_cookie'])->toBe('__Host-mp_remember_');
});

it('takes the cookie rules from the scheme of APP_URL alone, whatever its case', function (string $url, bool $secure) {
    $config = installConfig('session', $url);

    expect($config['secure'])->toBe($secure)
        ->and(str_starts_with($config['cookie'], '__Host-'))->toBe($secure)
        ->and(str_starts_with($config['xsrf_cookie'], '__Host-'))->toBe($secure)
        ->and(str_starts_with($config['remember_cookie'], '__Host-'))->toBe($secure);
})->with([
    ['https://app.example.test', true],
    ['HTTPS://app.example.test:8443', true],
    ['http://localhost', false],
    ['http://192.168.1.20:8095', false],
    ['', false],
]);

it('leaves the cookie flags and the first-party host out of the env template: APP_URL decides', function () {
    $example = file_get_contents(base_path('.env.example'));

    expect($example)->toContain("APP_ENV=production\n")
        ->toContain("SESSION_SAME_SITE=lax\n")
        ->toContain("SESSION_LIFETIME=129600\n")
        ->toContain("SESSION_DRIVER=redis-tiered\n")
        ->toContain("SESSION_CONNECTION=sessions\n")
        ->not->toContain('SESSION_HTTP_ONLY=false')
        ->not->toContain('SESSION_SECURE_COOKIE=')
        ->not->toContain('SESSION_COOKIE=')
        // only the app's own host is first-party for Sanctum (config/sanctum.php); dev origins never
        ->not->toContain('SANCTUM_STATEFUL_DOMAINS=');

    expect(installConfig('sanctum', 'https://app.example.test')['stateful'])->toBe(['app.example.test'])
        ->and(installConfig('sanctum', 'http://localhost:8095')['stateful'])->toBe(['localhost:8095']);
});

it('keeps a remembered login for 90 days, with secure cookies', function () {
    config(['session' => [...config('session'), ...productionSessionConfig(), 'driver' => 'array']]);
    $user = User::factory()->create();

    $response = login($user, remember: true)->assertOk();

    $session = sessionCookie($response);
    expect($session->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe('lax')
        ->and($session->getExpiresTime())->toBeGreaterThan(now()->addDays(89)->getTimestamp())
        ->toBeLessThanOrEqual(now()->addDays(90)->addMinute()->getTimestamp());

    $recaller = $response->getCookie(auth()->guard('web')->getRecallerName(), decrypt: false);
    expect($recaller)->not->toBeNull()
        ->and($recaller->getExpiresTime())->toBeGreaterThan(now()->addDays(89)->getTimestamp())
        ->toBeLessThanOrEqual(now()->addDays(90)->addMinute()->getTimestamp());

    expect($response->getCookie('XSRF-TOKEN', decrypt: false))->toBeNull();
    $xsrf = $response->getCookie(ValidateCsrfToken::cookieName(), decrypt: false);
    expect(ValidateCsrfToken::cookieName())->toBe('__Host-XSRF-TOKEN')
        ->and($xsrf)->not->toBeNull()
        ->and($xsrf->isSecure())->toBeTrue()
        ->and($xsrf->getPath())->toBe('/')
        ->and($xsrf->getDomain())->toBeNull()
        ->and($xsrf->isHttpOnly())->toBeFalse() // the SPA reads it
        ->and($xsrf->getSameSite())->toBe('lax');
});

it('accepts the token from the __Host-XSRF-TOKEN cookie as X-XSRF-TOKEN', function () {
    // CSRF is checked for real here (tests normally skip it).
    $this->app->instance('env', 'production');
    $spa = ['Referer' => 'https://app.example.test/login'];

    $cookie = $this->get('/sanctum/csrf-cookie', $spa)->assertNoContent()
        ->getCookie(ValidateCsrfToken::cookieName(), decrypt: false);
    expect($cookie)->not->toBeNull();

    // No token: refused with 419 (session expired / CSRF mismatch).
    $this->postJson('/api/v1/login', ['email' => 'x@example.test', 'password' => 'x'], $spa)->assertStatus(419);

    // The cookie's (encrypted) value sent back as the header: the CSRF check passes.
    $this->postJson('/api/v1/login', ['email' => 'x@example.test', 'password' => 'x'], [
        ...$spa,
        'X-XSRF-TOKEN' => $cookie->getValue(),
    ])->assertUnprocessable();
});

it('signs in over plain http with plain cookies no browser refuses', function () {
    config(['session' => [...config('session'), ...localSessionConfig(), 'driver' => 'array']]);
    $user = User::factory()->create();

    $response = login($user, remember: true)->assertOk();

    $names = collect($response->headers->getCookies())->map->getName();
    expect($names->filter(fn ($name) => str_starts_with($name, '__Host-')))->toBeEmpty()
        ->and($names->all())->toContain('mp_session', 'XSRF-TOKEN', 'mp_remember_web');

    foreach (['mp_session' => true, 'XSRF-TOKEN' => false, 'mp_remember_web' => true] as $name => $httpOnly) {
        $cookie = $response->getCookie($name, decrypt: false);
        expect($cookie->isSecure())->toBeFalse()
            ->and($cookie->isHttpOnly())->toBe($httpOnly)
            ->and($cookie->getPath())->toBe('/')
            ->and($cookie->getDomain())->toBeNull()
            ->and($cookie->getSameSite())->toBe('lax');
    }

    expect(auth()->guard('web')->getRecallerName())->toBe('mp_remember_web')
        ->and(ValidateCsrfToken::cookieName())->toBe('XSRF-TOKEN');
});

it('checks the CSRF token of a plain-http install from its XSRF-TOKEN cookie', function () {
    config(['session' => [...config('session'), ...localSessionConfig(), 'driver' => 'array']]);
    config(['sanctum.stateful' => ['localhost:8095']]);
    $this->app->instance('env', 'production');
    $spa = ['Referer' => 'http://localhost:8095/login'];

    $cookie = $this->get('/sanctum/csrf-cookie', $spa)->assertNoContent()->getCookie('XSRF-TOKEN', decrypt: false);
    expect($cookie)->not->toBeNull();

    $this->postJson('/api/v1/login', ['email' => 'x@example.test', 'password' => 'x'], $spa)->assertStatus(419);
    $this->postJson('/api/v1/login', ['email' => 'x@example.test', 'password' => 'x'], [
        ...$spa,
        'X-XSRF-TOKEN' => $cookie->getValue(),
    ])->assertUnprocessable();
});

it('signs a remembered browser in again over plain http, and deletes the cookie at logout', function () {
    config(['session' => [...config('session'), ...localSessionConfig(), 'driver' => 'array']]);
    config(['sanctum.stateful' => ['localhost:8095']]);
    $spa = ['Referer' => 'http://localhost:8095/'];
    $user = User::factory()->create();
    $remember = login($user, remember: true)->assertOk()->getCookie('mp_remember_web');

    app('session')->driver()->flush();
    freshGuards();
    $this->withCredentials()->withCookie('mp_remember_web', $remember->getValue());

    $this->getJson('/api/v1/user', $spa)->assertOk()->assertJsonPath('data.id', $user->id);

    $deleted = $this->postJson('/api/v1/logout', [], $spa)->getCookie('mp_remember_web', decrypt: false);
    expect($deleted)->not->toBeNull()
        ->and($deleted->getExpiresTime())->toBeLessThan(now()->getTimestamp())
        ->and($deleted->isSecure())->toBeFalse();
});

it('ends a login without "remember me" when the browser closes', function () {
    config(['session' => [...config('session'), ...productionSessionConfig(), 'driver' => 'array']]);
    $user = User::factory()->create();

    $response = login($user, remember: false)->assertOk();

    $session = sessionCookie($response);
    expect($session->getExpiresTime())->toBe(0)
        ->and($session->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue();
    expect($response->getCookie(auth()->guard('web')->getRecallerName(), decrypt: false))->toBeNull();
});

it('remembers across the two-factor challenge', function () {
    config(['session' => [...config('session'), ...productionSessionConfig(), 'driver' => 'array']]);
    $user = User::factory()->withTwoFactor()->create();

    login($user, remember: true)->assertJson(['two_factor' => true]);
    $response = $this->postJson('/api/v1/two-factor-challenge', ['code' => totp()])->assertNoContent();

    expect(sessionCookie($response)->getExpiresTime())->toBeGreaterThan(now()->addDays(89)->getTimestamp());
    expect($response->getCookie(auth()->guard('web')->getRecallerName(), decrypt: false))->not->toBeNull();
});
