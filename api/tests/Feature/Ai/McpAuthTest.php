<?php

use App\Domain\Ai\RunTokens;
use App\Http\Middleware\AuthenticateMcpRun;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Meal;
use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Ai\McpFixture;

/*
| The MCP server's door (POST /mcp): a per-run bearer token and nothing else. Unknown, malformed,
| expired, revoked tokens, a finished run and a disabled user are one 401; a good token runs as its
| user, and its scope decides which tools exist.
*/

uses(RefreshDatabase::class);

function mcpInitialize(string $token)
{
    return McpFixture::call($token, 'initialize', [
        'protocolVersion' => McpFixture::PROTOCOL,
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'claude-code', 'version' => 'test'],
    ]);
}

it('answers the initialize handshake, the initialized notification and ping for a good token', function () {
    $token = McpFixture::token(User::factory()->create());

    mcpInitialize($token)->assertOk()
        ->assertJsonPath('result.protocolVersion', McpFixture::PROTOCOL)
        ->assertJsonPath('result.serverInfo.name', 'MyPerformance')
        ->assertJsonPath('result.capabilities.tools.listChanged', false);
    // a notification has no id: 202, no body
    $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
    McpFixture::call($token, 'ping')->assertOk();
});

it('refuses every request without a good token with one 401, whatever the reason', function () {
    $user = User::factory()->create();
    $good = McpFixture::token($user);
    $job = AiJob::query()->forUser($user)->latest('id')->firstOrFail();

    $bodies = [];
    $try = function (?string $token) use (&$bodies) {
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = "Bearer {$token}";
        }
        $response = $this->withHeaders($headers)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $response->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
        $bodies[] = $response->getContent();
    };

    $try(null);                                              // missing
    $try('not-a-token');                                     // malformed
    $try(RunTokens::PREFIX.str_repeat('A', 43));             // well formed, unknown
    $try(substr($good, 0, -1).(str_ends_with($good, 'A') ? 'B' : 'A'));   // one character off

    // expired
    $this->travel(RunTokens::TTL_SECONDS + 1)->seconds();
    $try($good);
    $this->travelBack();

    // the run ended
    $job->forceFill(['status' => 'succeeded'])->save();
    $try($good);
    $job->forceFill(['status' => 'running'])->save();
    McpFixture::call($good, 'ping')->assertOk();

    // revoked
    RunTokens::revoke($job);
    $try($good);

    expect(array_unique($bodies))->toHaveCount(1); // the reason never reaches the caller
});

it('refuses GET and DELETE without a token, and answers them 405 with one', function () {
    $this->get('/mcp')->assertStatus(401);
    $this->delete('/mcp')->assertStatus(401);
    $token = McpFixture::token(User::factory()->create());
    $this->withHeaders(['Authorization' => "Bearer {$token}"])->get('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    $this->withHeaders(['Authorization' => "Bearer {$token}"])->delete('/mcp')->assertStatus(405);
});

it('keeps no session and sets no cookie on /mcp', function () {
    $token = McpFixture::token(User::factory()->create());
    $response = McpFixture::call($token, 'tools/list')->assertOk();
    expect($response->headers->getCookies())->toBe([]);
});

it('names every /mcp route and puts the token guard on each', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => $r->uri() === 'mcp');
    expect($routes->map->getName()->sort()->values()->all())->toBe(['mcp.messages', 'mcp.session', 'mcp.stream']);
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain(AuthenticateMcpRun::class)
            ->not->toContain('web')->not->toContain('api');
    }
});

it('stores only the hash of a token, 15 minutes at most, bound to its run, user and scope', function () {
    $user = User::factory()->create();
    $plain = McpFixture::token($user);
    $row = AiRunToken::query()->forUser($user)->sole();

    expect($plain)->toMatch(RunTokens::PATTERN)
        ->and($row->token_hash)->toBe(hash('sha256', $plain))
        ->and(DB::table('ai_run_tokens')->where('token_hash', $plain)->exists())->toBeFalse()
        ->and($row->scope)->toBe('chat')
        ->and((int) $row->user_id)->toBe($user->id)
        ->and($row->expires_at->lessThanOrEqualTo(now()->addSeconds(RunTokens::TTL_MAX)))->toBeTrue()
        ->and(json_encode($row->toArray()))->not->toContain($row->token_hash);

    // a longer life is cut to the maximum
    $job = AiJob::factory()->for($user)->create(['kind' => 'chat', 'status' => 'running']);
    RunTokens::mint($job, 'chat', null, 86400);
    expect(AiRunToken::query()->forUser($user)->where('ai_job_id', $job->id)->value('expires_at')->lessThanOrEqualTo(now()->addSeconds(RunTokens::TTL_MAX)))->toBeTrue();
});

it('mints an obradi token only for the job kind and a target of the same user', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $aMeal = Meal::factory()->for($a)->create(['status' => 'pending']);
    $bMeal = Meal::factory()->for($b)->create(['status' => 'pending']);
    $bSession = StrengthSession::factory()->for($b)->create();
    $mealJob = AiJob::factory()->for($a)->create(['kind' => 'meal_parse', 'status' => 'running']);
    $chatJob = AiJob::factory()->for($a)->create(['kind' => 'chat', 'status' => 'running']);

    expect(fn () => RunTokens::mint($mealJob, 'obradi_meal', $bMeal))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunTokens::mint($mealJob, 'obradi_strength', $bSession))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunTokens::mint($mealJob, 'obradi_meal'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunTokens::mint($chatJob, 'obradi_meal', $aMeal))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunTokens::mint($chatJob, 'chat', $aMeal))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunTokens::mint($chatJob, 'admin'))->toThrow(InvalidArgumentException::class);
    expect(RunTokens::mint($mealJob, 'obradi_meal', $aMeal))->toMatch(RunTokens::PATTERN);

    // and the database itself refuses a token naming another user's meal or a scope without its target
    $insert = fn (array $row) => DB::transaction(fn () => DB::table('ai_run_tokens')->insert($row + [
        'user_id' => $a->id, 'ai_job_id' => $mealJob->id, 'token_hash' => str_repeat('a', 64),
        'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect(fn () => $insert(['scope' => 'obradi_meal', 'meal_id' => $bMeal->id]))->toThrow(QueryException::class)
        ->and(fn () => $insert(['scope' => 'obradi_meal']))->toThrow(QueryException::class)
        ->and(fn () => $insert(['scope' => 'obradi_strength', 'meal_id' => $aMeal->id]))->toThrow(QueryException::class);
});

it('shows each scope only its own tools', function () {
    $user = User::factory()->create();
    $meal = Meal::factory()->for($user)->create(['status' => 'pending']);
    $session = StrengthSession::factory()->for($user)->create();

    $chat = McpFixture::toolNames(McpFixture::token($user));
    $meals = McpFixture::toolNames(McpFixture::token($user, 'obradi_meal', $meal));
    $gym = McpFixture::toolNames(McpFixture::token($user, 'obradi_strength', $session));

    expect($chat)->toContain('training_today', 'activities', 'activity', 'stats', 'readiness_load', 'zone_time',
        'wellness_journal', 'plan', 'season', 'inbox', 'food_day', 'food_week', 'pantry_search', 'strength', 'athlete_profile',
        'propose_plan_change', 'propose_meal_plan_change')
        ->not->toContain('cost_meal', 'parse_strength_session', 'meal_to_cost', 'session_to_parse')
        ->and($meals)->toEqualCanonicalizing(['meal_to_cost', 'pantry_search', 'food_day', 'cost_meal'])
        ->and($gym)->toEqualCanonicalizing(['session_to_parse', 'strength', 'parse_strength_session']);
});

it('describes every tool with a closed JSON schema', function () {
    $user = User::factory()->create();
    $meal = Meal::factory()->for($user)->create(['status' => 'pending']);
    $session = StrengthSession::factory()->for($user)->create();
    foreach ([McpFixture::token($user), McpFixture::token($user, 'obradi_meal', $meal), McpFixture::token($user, 'obradi_strength', $session)] as $token) {
        foreach (McpFixture::call($token, 'tools/list')->json('result.tools') as $tool) {
            expect($tool['inputSchema']['type'])->toBe('object')
                ->and($tool['inputSchema']['additionalProperties'])->toBeFalse($tool['name'])
                ->and(mb_strlen($tool['description']))->toBeGreaterThan(80);
            array_walk_recursive($tool['inputSchema'], fn () => null);
            $walk = function (array $schema) use (&$walk, $tool): void {
                if (($schema['type'] ?? null) === 'object' && isset($schema['properties'])) {
                    expect($schema['additionalProperties'] ?? null)->toBeFalse("{$tool['name']}: a nested object is open");
                }
                foreach ($schema as $value) {
                    if (is_array($value)) {
                        $walk($value);
                    }
                }
            };
            $walk($tool['inputSchema']);
        }
    }
});
