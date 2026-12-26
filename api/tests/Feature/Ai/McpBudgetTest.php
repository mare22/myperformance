<?php

use App\Models\AiRunToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Nutrition\NutritionFixture;

/*
| A run's budget (tool calls per minute and per run, HTTP requests per minute, the size of an
| answer) and what is logged about each call: the run, the tool, the time and the outcome - never
| the user's own words.
*/

uses(RefreshDatabase::class);

it('stops a run that spends its tool calls, and counts them on the token', function () {
    config(['ai.mcp.calls_per_run' => 3]);
    $user = User::factory()->create();
    $token = McpFixture::token($user);
    for ($i = 0; $i < 3; $i++) {
        McpFixture::read($token, 'plan');
    }
    expect(McpFixture::error($token, 'plan'))->toContain('run_budget_spent')
        ->and(AiRunToken::query()->forUser($user)->value('tool_calls'))->toBe(3);
    // another run of the same user has its own budget
    McpFixture::read(McpFixture::token($user), 'plan');
});

it('slows a run that calls tools too fast', function () {
    config(['ai.mcp.calls_per_minute' => 2]);
    $token = McpFixture::token(User::factory()->create());
    McpFixture::read($token, 'plan');
    McpFixture::read($token, 'plan');
    expect(McpFixture::error($token, 'plan'))->toContain('rate_limited');
    $this->travel(61)->seconds();
    McpFixture::read($token, 'plan');
});

it('answers 429 to a flood of requests on one token', function () {
    config(['ai.mcp.requests_per_minute' => 3]);
    $token = McpFixture::token(User::factory()->create());
    for ($i = 0; $i < 3; $i++) {
        McpFixture::call($token, 'ping')->assertOk();
    }
    McpFixture::call($token, 'ping')->assertStatus(429)->assertHeader('Retry-After');
});

it('refuses an answer too large for the agent and asks for a narrower one', function () {
    config(['ai.mcp.max_result_bytes' => 200]);
    $token = McpFixture::token(NutritionFixture::user());
    expect(McpFixture::error($token, 'food_day'))->toContain('result_too_large')->toContain('narrower');
});

it('logs every tool call with its run, tool, time and outcome, and never the user\'s words', function () {
    Log::spy();
    $user = NutritionFixture::user();
    $meal = NutritionFixture::pending($user, now()->toDateString(), 'lunch', 'tajna supa od koprive');
    $token = McpFixture::token($user, AiRunToken::SCOPE_OBRADI_MEAL, $meal);
    McpFixture::read($token, 'meal_to_cost');
    McpFixture::error($token, 'cost_meal', ['question' => 'tajna supa od koprive?', 'user_id' => 7]);

    $calls = [];
    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$calls) {
        if ($message === 'MCP tool call') {
            $calls[] = $context;
        }

        return true;
    });
    expect($calls)->toHaveCount(2)
        ->and($calls[0])->toMatchArray(['tool' => 'meal_to_cost', 'ok' => true, 'scope' => 'obradi_meal', 'user' => $user->id, 'args' => [], 'args_hash' => null])
        ->and($calls[1])->toMatchArray(['tool' => 'cost_meal', 'ok' => false, 'error' => 'invalid_arguments', 'args' => ['question', 'user_id']])
        ->and(strlen($calls[1]['args_hash']))->toBe(12)
        ->and($calls[0]['ms'])->toBeInt()
        ->and(json_encode($calls))->not->toContain('kopriv');
});

it('logs a refused token with its reason and never the token', function () {
    Log::spy();
    $this->withHeaders(['Authorization' => 'Bearer mpr_'.str_repeat('Z', 43)])->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $message === 'MCP request refused'
        && $context['reason'] === 'unknown' && ! str_contains((string) json_encode($context), 'ZZZZ'));
});
