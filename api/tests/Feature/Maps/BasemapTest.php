<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

/*
| GET /api/v1/tiles/{archive}.pmtiles: the self-hosted basemap, read with Range requests. Only a
| signed-in user with two-factor gets it (a tile request is a coordinate), it is the same archive
| for every user, a byte range is a 206, and behind mp-nginx the route is only nginx's auth check
| (204; nginx then serves the bytes). The archive here is synthetic bytes, not the real basemap.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/mp-basemap-test-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root);
    // 64 KiB of known bytes: byte i is i mod 251.
    $this->bytes = implode('', array_map(fn ($i) => chr($i % 251), range(0, 65535)));
    file_put_contents($this->root.'/basemap.pmtiles', $this->bytes);
    config(['maps.basemap_root' => $this->root]);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('refuses a visitor and a user with a temporary password still to replace', function () {
    $this->get('/api/v1/tiles/basemap.pmtiles', ['Range' => 'bytes=0-126'])
        ->assertUnauthorized();
    $this->getJson('/api/v1/tiles/basemap.pmtiles')->assertUnauthorized();

    $this->actingAs(User::factory()->create(['temporary_password_expires_at' => now()->addDay()]))
        ->getJson('/api/v1/tiles/basemap.pmtiles')
        ->assertForbidden()
        ->assertJson(['code' => 'password_change_required']);
});

it('serves a byte range as 206 to any signed-in user, privately cached', function () {
    foreach ([User::factory()->withTwoFactor()->create(), User::factory()->withTwoFactor()->create()] as $user) {
        freshGuards();
        $response = $this->actingAs($user)->get('/api/v1/tiles/basemap.pmtiles', ['Range' => 'bytes=1000-1999']);

        $response->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 1000-1999/65536')
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Type', 'application/octet-stream');
        expect($response->streamedContent())->toBe(substr($this->bytes, 1000, 1000))
            ->and($response->headers->get('Cache-Control'))->toContain('private')
            ->and($response->headers->get('Cache-Control'))->toContain('max-age=86400')
            ->and($response->headers->get('Cache-Control'))->not->toContain('public')
            ->and($response->headers->get('ETag'))->not->toBeNull();
    }
});

it('serves the whole archive without a range', function () {
    $response = $this->actingAs(User::factory()->withTwoFactor()->create())->get('/api/v1/tiles/basemap.pmtiles');

    $response->assertOk();
    expect(strlen($response->streamedContent()))->toBe(65536);
});

it('answers nginx\'s auth subrequest with 204 for a signed-in user, and no bytes', function () {
    // mp-nginx asks with the FastCGI param MP_BASEMAP_AUTH=1, then serves the file itself.
    $response = $this->actingAs(User::factory()->withTwoFactor()->create())
        ->withServerVariables(['MP_BASEMAP_AUTH' => '1'])
        ->get('/api/v1/tiles/basemap.pmtiles', ['Range' => 'bytes=0-126']);

    $response->assertNoContent();
    expect($response->getContent())->toBe('');
});

it('refuses nginx\'s auth subrequest for a visitor and a user with a temporary password still to replace', function () {
    $this->withServerVariables(['MP_BASEMAP_AUTH' => '1'])
        ->getJson('/api/v1/tiles/basemap.pmtiles')
        ->assertUnauthorized();

    $this->actingAs(User::factory()->create(['temporary_password_expires_at' => now()->addDay()]))
        ->withServerVariables(['MP_BASEMAP_AUTH' => '1'])
        ->getJson('/api/v1/tiles/basemap.pmtiles')
        ->assertForbidden();
});

it('never takes the auth mode from the client', function () {
    // A request header reaches PHP as HTTP_MP_BASEMAP_AUTH, never as the server param.
    $response = $this->actingAs(User::factory()->withTwoFactor()->create())
        ->get('/api/v1/tiles/basemap.pmtiles', ['Range' => 'bytes=0-9', 'MP-Basemap-Auth' => '1']);

    $response->assertStatus(206);
    expect($response->streamedContent())->toBe(substr($this->bytes, 0, 10));
});

it('answers 404 for an archive it does not serve or does not have', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create());

    $this->getJson('/api/v1/tiles/other.pmtiles')->assertNotFound()->assertJson(['code' => 'basemap_missing']);
    $this->getJson('/api/v1/tiles/..%2Fbasemap.pmtiles')->assertNotFound();
    $this->getJson('/api/v1/tiles/basemap.json')->assertNotFound();

    unlink($this->root.'/basemap.pmtiles');
    $this->getJson('/api/v1/tiles/basemap.pmtiles')->assertNotFound()->assertJson(['code' => 'basemap_missing']);
});

it('offers no write', function () {
    $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->getName() === 'api.v1.tiles.show');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toBe(['GET', 'HEAD'])
        ->and($route->gatherMiddleware())->toContain('auth:sanctum');
});
