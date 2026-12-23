<?php

use App\Domain\Push\Base64Url as B64;
use App\Domain\Push\EcKeys;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\WebPushReceiver;

/*
| Web Push devices: config, subscribe (idempotent by endpoint, taken over from another account on
| the same browser), remove, the morning settings, the test notification - encrypted, VAPID-signed
| and decryptable by the subscriber - and the cleanup of dead devices. Push services are faked;
| nothing leaves the box.
*/

uses(RefreshDatabase::class);

const PUSH_SPA = ['Referer' => 'https://app.example.test/'];

beforeEach(function () {
    $vapid = EcKeys::generate();
    openssl_pkey_export($vapid, $pem);
    $this->vapid = $vapid;
    config(['push.vapid_private_pem' => $pem, 'push.allowed_hosts' => ['web.push.apple.com', '*.push.services.mozilla.com']]);
    Http::preventStrayRequests();
    $this->user = User::factory()->withTwoFactor()->create();
});

/** A browser's subscription: its private key (to decrypt what it receives) and the JSON it hands over. */
function pushBrowser(string $endpoint = 'https://web.push.apple.com/QAbc-synthetic'): array
{
    $key = EcKeys::generate();
    $auth = random_bytes(16);

    return ['key' => $key, 'auth' => $auth, 'json' => [
        'endpoint' => $endpoint, 'keys' => ['p256dh' => B64::encode(EcKeys::point($key)), 'auth' => B64::encode($auth)], 'label' => 'iPhone Safari',
    ]];
}

it('hands out the VAPID public key, or says not_configured without one', function () {
    $this->actingAs($this->user)->getJson('/api/v1/push')->assertOk()
        ->assertJsonPath('supported', true)->assertJsonPath('public_key', B64::encode(EcKeys::point($this->vapid)))
        ->assertJsonPath('devices', [])->assertJsonPath('morning.enabled', false)->assertJsonPath('morning.time', '07:30')
        ->assertJsonPath('morning.timezone', 'Europe/Belgrade');

    config(['push.vapid_private_pem' => null, 'push.vapid_key_file' => '/nonexistent/vapid.pem']);
    $this->getJson('/api/v1/push')->assertOk()->assertJsonPath('supported', false)->assertJsonPath('reason', 'not_configured')
        ->assertJsonPath('public_key', null);
    $this->withHeaders(PUSH_SPA)->postJson('/api/v1/push/subscriptions', pushBrowser()['json'])->assertStatus(409)->assertJsonPath('code', 'not_configured');
});

it('registers a device once per endpoint: 201, then 200 replayed with the new keys', function () {
    $b = pushBrowser();
    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/subscriptions', $b['json'])->assertCreated()
        ->assertJsonPath('replayed', false)->assertJsonPath('device.label', 'iPhone Safari')
        ->assertJsonPath('device.endpoint_hash', substr(hash('sha256', $b['json']['endpoint']), 0, 16))
        ->assertJsonPath('device.service', 'web.push.apple.com')->assertJsonCount(1, 'devices');

    $again = pushBrowser();
    $response = $this->postJson('/api/v1/push/subscriptions', $again['json'])->assertOk()->assertJsonPath('replayed', true)->assertJsonCount(1, 'devices');
    expect($response->getContent())->not->toContain($b['json']['endpoint'])->not->toContain($again['json']['keys']['auth']);

    $row = PushSubscription::forUser($this->user)->sole();
    expect($row->public_key)->toBe($again['json']['keys']['p256dh']);
    $raw = (array) DB::table('push_subscriptions')->where('id', $row->id)->first();
    expect($raw['public_key'])->not->toBe($again['json']['keys']['p256dh'])->and($raw['auth_token'])->not->toBe($again['json']['keys']['auth']);
});

it('only sends to real push services: no http, no internal host, no bad key', function (string $endpoint) {
    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/subscriptions', pushBrowser($endpoint)['json'])
        ->assertStatus(422)->assertJsonPath('code', 'endpoint_not_allowed');
})->with([
    'http' => 'http://web.push.apple.com/x',
    'internal' => 'https://mp-postgres:5432/x',
    'address' => 'https://10.0.4.4/x',
    'lookalike' => 'https://web.push.apple.com.evil.test/x',
    'port' => 'https://web.push.apple.com:8443/x',
    'userinfo' => 'https://user:pw@web.push.apple.com/x',
]);

it('refuses keys that are not a P-256 point and an auth secret of the wrong size', function () {
    $b = pushBrowser();
    $b['json']['keys']['p256dh'] = B64::encode("\x04".str_repeat("\x01", 64));
    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/subscriptions', $b['json'])->assertStatus(422)->assertJsonPath('code', 'invalid_subscription');
    $b = pushBrowser();
    $b['json']['keys']['auth'] = B64::encode(random_bytes(8));
    $this->postJson('/api/v1/push/subscriptions', $b['json'])->assertStatus(422)->assertJsonPath('code', 'invalid_subscription');
    expect(PushSubscription::forUser($this->user)->count())->toBe(0);
});

it('moves an endpoint to whoever subscribed last on that browser, touching nothing else of the other account', function () {
    $other = User::factory()->withTwoFactor()->create();
    $shared = pushBrowser('https://web.push.apple.com/same-browser');
    PushSubscription::factory()->for($other)->create(['endpoint' => $shared['json']['endpoint']]);
    $kept = PushSubscription::factory()->for($other)->create(['endpoint' => 'https://web.push.apple.com/their-phone']);

    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/subscriptions', $shared['json'])->assertCreated();

    expect(PushSubscription::forUser($other)->pluck('id')->all())->toBe([$kept->id])
        ->and(PushSubscription::forUser($this->user)->sole()->endpoint)->toBe($shared['json']['endpoint']);
});

it('removes a device by id or by endpoint, and never another user\'s', function () {
    $other = User::factory()->withTwoFactor()->create();
    $theirs = PushSubscription::factory()->for($other)->create(['endpoint' => 'https://web.push.apple.com/theirs']);
    $mine = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/mine']);
    $second = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/mine-2']);

    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->deleteJson("/api/v1/push/subscriptions/{$theirs->id}")->assertNotFound();
    $this->postJson('/api/v1/push/subscriptions/remove', ['endpoint' => $theirs->endpoint])->assertOk()->assertJsonPath('removed', false);
    $this->getJson('/api/v1/push')->assertJsonCount(2, 'devices');
    expect(PushSubscription::forUser($other)->count())->toBe(1);

    $this->deleteJson("/api/v1/push/subscriptions/{$mine->id}")->assertOk()->assertJsonCount(1, 'devices');
    $this->postJson('/api/v1/push/subscriptions/remove', ['endpoint' => $second->endpoint])->assertOk()->assertJsonPath('removed', true)->assertJsonCount(0, 'devices');
});

it('saves the morning settings field by field, and answers 409 to a stale write', function () {
    $this->actingAs($this->user)->withHeaders(PUSH_SPA);
    $at = $this->getJson('/api/v1/push')->json('updated_at');

    $this->patchJson('/api/v1/push/morning', ['enabled' => true, 'updated_at' => $at])->assertOk()
        ->assertJsonPath('morning.enabled', true)->assertJsonPath('morning.time', '07:30');
    $this->travel(2)->seconds();
    $this->patchJson('/api/v1/push/morning', ['time' => '06:45'])->assertOk()
        ->assertJsonPath('morning.enabled', true)->assertJsonPath('morning.time', '06:45');

    $this->patchJson('/api/v1/push/morning', ['enabled' => false, 'updated_at' => $at])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.morning.enabled', true);
    $this->patchJson('/api/v1/push/morning', ['time' => '25:00'])->assertStatus(422)->assertJsonPath('errors.time.0', 'regex');
    $this->patchJson('/api/v1/push/morning', ['time' => '6:45'])->assertStatus(422);
});

it('sends a test notification every device can decrypt, signed with the VAPID key', function () {
    $phone = pushBrowser('https://web.push.apple.com/phone');
    $laptop = pushBrowser('https://updates.push.services.mozilla.com/wpush/v2/laptop');
    Http::fake(['web.push.apple.com/*' => Http::response('', 201), 'updates.push.services.mozilla.com/*' => Http::response('', 201)]);
    $this->actingAs($this->user)->withHeaders(PUSH_SPA);
    $this->postJson('/api/v1/push/subscriptions', $phone['json'])->assertCreated();
    $this->postJson('/api/v1/push/subscriptions', $laptop['json'])->assertCreated();

    $this->postJson('/api/v1/push/test')->assertOk()->assertJsonPath('devices', 2)->assertJsonPath('sent', 2)->assertJsonPath('failed', 0);

    $requests = Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($requests)->toHaveCount(2);
    foreach ([[$requests[0], $phone], [$requests[1], $laptop]] as [$request, $browser]) {
        /** @var Request $request */
        expect($request->url())->toBe($browser['json']['endpoint'])
            ->and($request->header('Content-Encoding')[0])->toBe('aes128gcm')
            ->and($request->header('TTL')[0])->toBe('600');
        $document = json_decode(WebPushReceiver::decrypt($request->body(), $browser['key'], $browser['auth']), true);
        expect($document['web_push'])->toBe(8030)
            ->and($document['notification'])->toMatchArray(['title' => 'Probno obaveštenje', 'navigate' => 'https://app.example.test/']);

        preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $request->header('Authorization')[0], $m);
        $claims = json_decode(B64::decode($m[2]), true);
        $origin = parse_url($browser['json']['endpoint'], PHP_URL_SCHEME).'://'.parse_url($browser['json']['endpoint'], PHP_URL_HOST);
        expect($claims['aud'])->toBe($origin)->and($claims['exp'])->toBeGreaterThan(time())->and($claims['sub'])->toStartWith('https://')
            ->and($m[4])->toBe(B64::encode(EcKeys::point($this->vapid)))
            ->and(WebPushReceiver::verifyEs256("{$m[1]}.{$m[2]}", B64::decode($m[3]), EcKeys::publicFromPoint(B64::decode($m[4]))))->toBeTrue();
    }
    expect(PushSubscription::forUser($this->user)->whereNotNull('last_success_at')->count())->toBe(2);
});

it('deletes a device the push service says is gone (404/410) and counts other failures', function () {
    $gone = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/gone',
        'public_key' => B64::encode(EcKeys::point(EcKeys::generate())), 'auth_token' => B64::encode(random_bytes(16))]);
    $flaky = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/flaky',
        'public_key' => B64::encode(EcKeys::point(EcKeys::generate())), 'auth_token' => B64::encode(random_bytes(16))]);
    $broken = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/broken']); // keys that do not decode
    Http::fake(['web.push.apple.com/gone' => Http::response('', 410), 'web.push.apple.com/flaky' => Http::response('', 500)]);

    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/test')->assertOk()
        ->assertJsonPath('devices', 3)->assertJsonPath('sent', 0)->assertJsonPath('removed', 2)->assertJsonPath('failed', 1);

    expect(PushSubscription::forUser($this->user)->pluck('id')->all())->toBe([$flaky->id])
        ->and(PushSubscription::forUser($this->user)->sole()->failure_count)->toBe(1);
    expect($gone->id)->not->toBe($broken->id);
});

it('never follows a redirect from a push service: one request, counted as a failure', function () {
    $device = PushSubscription::factory()->for($this->user)->create(['endpoint' => 'https://web.push.apple.com/moved',
        'public_key' => B64::encode(EcKeys::point(EcKeys::generate())), 'auth_token' => B64::encode(random_bytes(16))]);
    Http::fake([
        'web.push.apple.com/*' => Http::response('', 301, ['Location' => 'http://mp-postgres:5432/']),
        'mp-postgres*' => Http::response('', 201),
    ]);

    $this->actingAs($this->user)->withHeaders(PUSH_SPA)->postJson('/api/v1/push/test')->assertOk()
        ->assertJsonPath('devices', 1)->assertJsonPath('sent', 0)->assertJsonPath('failed', 1);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'mp-postgres'));
    expect($device->refresh()->failure_count)->toBe(1)->and($device->last_success_at)->toBeNull();
});

it('needs a signed-in user, and not one with a temporary password still to replace', function () {
    $this->getJson('/api/v1/push')->assertUnauthorized();
    $this->postJson('/api/v1/push/test')->assertUnauthorized();
    $this->actingAs(User::factory()->create(['temporary_password_expires_at' => now()->addDay()]))->getJson('/api/v1/push')
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
});
