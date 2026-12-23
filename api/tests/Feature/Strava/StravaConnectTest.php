<?php

use App\Domain\Strava\Connection;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MockStrava;

/*
| Connecting Strava (OAuth), the status the settings screen draws and disconnecting. Everything
| runs against MockStrava; nothing reaches strava.com.
*/

uses(RefreshDatabase::class);

const STRAVA_SPA = ['Referer' => 'https://app.example.test/'];

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-strava-connect-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $this->raw]);
    $this->user = User::factory()->withTwoFactor()->create();
    $this->strava = (new MockStrava)->install();
    Queue::fake([StravaSyncJob::class]);
});

afterEach(fn () => File::deleteDirectory($this->raw));

/** Start a connect as the SPA does and return the state from the authorize URL. */
function stravaStart(User $user): string
{
    $url = test()->actingAs($user)->withHeaders(STRAVA_SPA)->postJson('/api/v1/strava/connect')->assertOk()->json('authorize_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return $q['state'];
}

it('says not_configured and refuses to connect without credentials', function () {
    config(['strava.credentials' => []]);

    $this->actingAs($this->user)->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('configured', false)->assertJsonPath('available', false)->assertJsonPath('reason', 'not_configured')
        ->assertJsonPath('connected', false);
    $this->withHeaders(STRAVA_SPA)->postJson('/api/v1/strava/connect')->assertStatus(409)->assertJsonPath('code', 'not_configured');
    $this->postJson('/api/v1/strava/sync')->assertStatus(409)->assertJsonPath('code', 'not_configured');
});

it('connects: state bound to the session, tokens stored encrypted, the first sync queued', function () {
    $state = stravaStart($this->user);
    $url = $this->postJson('/api/v1/strava/connect')->json('authorize_url');
    expect($url)->toStartWith('https://www.strava.com/oauth/authorize?')
        ->toContain('client_id='.MockStrava::CLIENT_ID)
        ->toContain('scope=read%2Cactivity%3Aread_all')
        ->toContain('redirect_uri='.urlencode('https://app.example.test/settings/strava/callback'));
    $state = stravaStart($this->user); // the newest start is the one that counts

    $response = $this->postJson('/api/v1/strava/connect/complete', [
        'code' => $this->strava->code(), 'state' => $state, 'scope' => 'read,activity:read_all',
    ])->assertCreated()->assertJsonPath('connected', true)->assertJsonPath('account.athlete_id', '7001');
    expect($response->getContent())->not->toContain('acc-')->not->toContain('ref-');

    $raw = (array) DB::table('source_connections')->where('user_id', $this->user->id)->first();
    expect($raw['access_token'])->not->toStartWith('acc-')->and($raw['credential'])->not->toStartWith('ref-');
    $account = SourceConnection::forUser($this->user)->sole();
    expect($account->access_token)->toStartWith('acc-')->and($account->scopes)->toBe(['read', 'activity:read_all']);
    Queue::assertPushed(StravaSyncJob::class, fn ($job) => $job->userId === $this->user->id && $job->mode === 'connect');

    // the state was used once
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => $state, 'scope' => 'read,activity:read_all'])
        ->assertStatus(422)->assertJsonPath('code', 'state_mismatch');
});

it('refuses a state that is not this session\'s, an expired one, and a refusal at Strava', function () {
    stravaStart($this->user);
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => 'forged-state', 'scope' => 'read,activity:read_all'])
        ->assertStatus(422)->assertJsonPath('code', 'state_mismatch');

    $state = stravaStart($this->user);
    $this->travel(11)->minutes();
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => $state, 'scope' => 'read,activity:read_all'])
        ->assertStatus(422)->assertJsonPath('code', 'state_mismatch');

    $state = stravaStart($this->user);
    $this->postJson('/api/v1/strava/connect/complete', ['error' => 'access_denied', 'state' => $state])
        ->assertStatus(422)->assertJsonPath('code', 'access_denied');

    expect(SourceConnection::forUser($this->user)->count())->toBe(0)
        ->and($this->strava->get('token_calls'))->toBe(0);
});

it('refuses a grant without activity:read_all and revokes it at Strava', function () {
    $state = stravaStart($this->user);
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => $state, 'scope' => 'read'])
        ->assertStatus(422)->assertJsonPath('code', 'scope_missing')->assertJsonPath('missing', ['activity:read_all']);

    expect(SourceConnection::forUser($this->user)->count())->toBe(0)
        ->and($this->strava->get('deauthorized'))->toBe(1);
});

it('refuses a Strava athlete already linked to another account, with a generic code', function () {
    $other = User::factory()->withTwoFactor()->create(['email' => 'someone-else@example.test']);
    SourceConnection::factory()->for($other)->create(['external_account_id' => '7001']);

    $state = stravaStart($this->user);
    $response = $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => $state, 'scope' => 'read,activity:read_all'])
        ->assertStatus(409)->assertJsonPath('code', 'strava_account_in_use');

    expect($response->getContent())->not->toContain('someone-else')->not->toContain((string) $other->id)
        ->and(SourceConnection::forUser($this->user)->count())->toBe(0)
        ->and($this->strava->get('deauthorized'))->toBe(1);
});

it('disconnects: revoked at Strava, tokens forgotten, the data kept', function () {
    [$access, $refresh] = $this->strava->grant();
    SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh]);

    $this->actingAs($this->user)->withHeaders(STRAVA_SPA)->deleteJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('connected', false)->assertJsonPath('revoked_at_strava', true);

    $account = SourceConnection::forUser($this->user)->sole();
    expect($account->access_token)->toBeNull()->and($account->credential)->toBeNull()
        ->and($account->disconnected_at)->not->toBeNull()
        ->and($this->strava->get('deauthorized'))->toBe(1);
    $this->deleteJson('/api/v1/strava')->assertStatus(409)->assertJsonPath('code', 'not_connected');
    $this->postJson('/api/v1/strava/sync')->assertStatus(409)->assertJsonPath('code', 'not_connected');
});

it('queues a sync on request for a connected account', function () {
    SourceConnection::factory()->for($this->user)->create();
    $this->actingAs($this->user)->withHeaders(STRAVA_SPA)->postJson('/api/v1/strava/sync')->assertStatus(202)->assertJsonPath('queued', true);
    Queue::assertPushed(StravaSyncJob::class, fn ($job) => $job->userId === $this->user->id && $job->mode === 'manual');
});

it('shows each user only their own connection, and no route takes another user\'s', function () {
    SourceConnection::factory()->for($this->user)->create(['external_account_id' => '7001']);
    $b = User::factory()->withTwoFactor()->create();

    $this->actingAs($b)->withHeaders(STRAVA_SPA)->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('connected', false)->assertJsonPath('account', null);
    $this->postJson('/api/v1/strava/sync')->assertStatus(409)->assertJsonPath('code', 'not_connected');
    $this->deleteJson('/api/v1/strava')->assertStatus(409)->assertJsonPath('code', 'not_connected');
    expect(SourceConnection::forUser($this->user)->sole()->credential)->not->toBeNull();

    // a state is bound to the user who started it, even inside the same session
    $this->withSession([Connection::SESSION_KEY => ['state' => hash('sha256', 'a-state'), 'user_id' => $this->user->id, 'at' => now()->getTimestamp()]]);
    $this->postJson('/api/v1/strava/connect/complete', ['code' => $this->strava->code(), 'state' => 'a-state', 'scope' => 'read,activity:read_all'])
        ->assertStatus(422)->assertJsonPath('code', 'state_mismatch');
    expect(SourceConnection::forUser($b)->count())->toBe(0);
});

it('needs a signed-in user, with no temporary password left to replace, for every route but the webhook', function () {
    foreach ([['get', '/api/v1/strava'], ['post', '/api/v1/strava/connect'], ['post', '/api/v1/strava/sync'], ['delete', '/api/v1/strava']] as [$m, $uri]) {
        $this->{$m.'Json'}($uri)->assertUnauthorized();
    }
    $temporary = User::factory()->create(['temporary_password_expires_at' => now()->addDay()]);
    $this->actingAs($temporary)->getJson('/api/v1/strava')->assertForbidden()->assertJsonPath('code', 'password_change_required');
});

it('keeps the OAuth state in the session under one key', function () {
    expect(Connection::SESSION_KEY)->toBe('strava.oauth');
});
