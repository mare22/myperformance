<?php

use Illuminate\Support\Facades\Route;

it('registers no storage/{path} route for the local disk', function () {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->map->uri()->filter(fn ($uri) => str_starts_with($uri, 'storage')))->toBeEmpty();

    $this->get('/storage/x')->assertNotFound();
    $this->put('/storage/x', ['a' => 'b'])->assertNotFound();
});

it('treats only the app\'s own host as the first-party SPA', function () {
    expect(config('sanctum.stateful'))->toBe(['app.example.test']);

    $config = require base_path('config/sanctum.php');
    expect($config['stateful'])->not->toContain('localhost:5173', '127.0.0.1:5173', 'localhost:8095');
});
