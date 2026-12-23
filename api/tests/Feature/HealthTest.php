<?php

use Illuminate\Support\Facades\Redis;

it('reports the app and its dependencies', function () {
    $response = $this->getJson('/api/v1/health');

    $response->assertJsonStructure(['ok', 'app', 'db', 'redis'])
        ->assertJsonPath('app', true)
        ->assertJsonPath('db', true);

    expect($response->json('ok'))->toBe($response->json('db') && $response->json('redis'));
});

it('says 503 and false when a dependency is down', function () {
    config(['database.redis.default.port' => 1]);
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');

    $this->getJson('/api/v1/health')
        ->assertStatus(503)
        ->assertJson(['ok' => false, 'app' => true, 'redis' => false]);
});
