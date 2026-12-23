<?php

use App\Models\User;
use App\Session\TieredCacheSessionHandler;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

/** The handler with production's numbers, on an in-memory cache. */
function tieredHandler(): TieredCacheSessionHandler
{
    return new TieredCacheSessionHandler(new Repository(new ArrayStore), 60 * 24 * 90, 12 * 60, 15);
}

/** A payload exactly as Laravel's session Store hands it to the handler. */
function sessionPayload(array $attributes): string
{
    $store = new Store('s', tieredHandler());
    foreach ($attributes as $key => $value) {
        $store->put($key, $value);
    }

    return serialize($store->all());
}

/**
 * Switch this test's sessions to the redis-tiered driver on an array store, and return the cache
 * the handler writes to.
 */
function useTieredSessions(): Repository
{
    config(['session.driver' => 'redis-tiered', 'session.store' => 'array']);
    app('session')->forgetDrivers();

    return app('session')->driver()->getHandler()->getCache();
}

it('gives a session nobody is signed in to 15 minutes', function () {
    $handler = tieredHandler();
    $userKey = Auth::guard('web')->getName();

    expect($handler->minutesFor(sessionPayload(['_token' => 'x'])))->toBe(15)
        // a login waiting for its two-factor code is not signed in yet
        ->and($handler->minutesFor(sessionPayload(['login.id' => 1, 'login.remember' => true])))->toBe(15)
        ->and($handler->minutesFor(sessionPayload([$userKey => 1, 'auth.remember' => false])))->toBe(12 * 60)
        ->and($handler->minutesFor(sessionPayload([$userKey => 1])))->toBe(12 * 60)
        ->and($handler->minutesFor(sessionPayload([$userKey => 1, 'auth.remember' => true])))->toBe(60 * 24 * 90)
        // a value that merely looks like the key does not count
        ->and($handler->minutesFor(sessionPayload(['url.intended' => '/'.$userKey])))->toBe(15)
        ->and($handler->minutesFor('not a session'))->toBe(15);
});

it('lets an anonymous session from /sanctum/csrf-cookie expire after 15 minutes', function () {
    $cache = useTieredSessions();

    $this->get('/sanctum/csrf-cookie')->assertNoContent();
    $id = session()->getId();
    expect($cache->has($id))->toBeTrue();

    $this->travel(14)->minutes();
    expect($cache->has($id))->toBeTrue();

    $this->travel(2)->minutes();
    expect($cache->has($id))->toBeFalse();
});

it('keeps a remembered login for 90 days and an unremembered one for 12 hours of inactivity', function (bool $remember, int $hours) {
    $cache = useTieredSessions();
    $user = User::factory()->create();

    login($user, remember: $remember)->assertOk();
    $id = session()->getId();

    $this->travel($hours)->hours();
    $this->travel(-1)->minutes();
    expect($cache->has($id))->toBeTrue();

    $this->travel(2)->minutes();
    expect($cache->has($id))->toBeFalse();
})->with([
    'remembered' => [true, 24 * 90],
    'not remembered' => [false, 12],
]);
