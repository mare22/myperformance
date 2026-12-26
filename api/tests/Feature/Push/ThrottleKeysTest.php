<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\MockStrava;

/*
| Each rate-limited Strava and Web Push route counts on its own. Laravel's `throttle:N,M`
| without a prefix keys by the user alone, so every such route would share one counter: opening
| Notifications a few times would then answer 429 to connecting Strava. Each limit carries its own
| prefix.
*/

uses(RefreshDatabase::class);

it('keeps one route\'s rate limit from spending another\'s', function () {
    Http::preventStrayRequests();
    (new MockStrava)->install();
    $user = User::factory()->withTwoFactor()->create();

    for ($i = 0; $i < 12; $i++) {
        $this->actingAs($user)->getJson('/api/v1/push/morning/preview')->assertOk();
    }
    // a sync for an account without Strava is a 409, not a 429: its own counter is untouched
    $this->actingAs($user)->withHeader('Referer', 'https://app.example.test/')
        ->postJson('/api/v1/strava/sync')->assertStatus(409)->assertJsonPath('code', 'not_connected');
    $this->postJson('/api/v1/strava/connect')->assertOk();
});

it('declares every Strava and Web Push throttle with a prefix of its own', function () {
    $prefixes = [];
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! preg_match('/^api\.v1\.(strava|push)\./', $name)) {
            continue;
        }
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'throttle:')) {
                $parts = explode(',', substr($m, 9));
                expect($parts)->toHaveCount(3, "{$name} throttles without a prefix: {$m}");
                $prefixes[$name] = $parts[2];
            }
        }
    }
    expect($prefixes)->not->toBeEmpty();
});
