<?php

namespace Tests\Feature\Ai;

use App\Domain\Ai\RunTokens;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the MCP server tests: a run (an ai_jobs row) with a minted token, and JSON-RPC calls
 * to POST /mcp as the agent makes them (Claude Code's MCP client: the initialize handshake,
 * protocol version header, bearer token). Synthetic users only.
 */
final class McpFixture
{
    public const PROTOCOL = '2025-06-18';

    private static int $ids = 0;

    /** A running job of the kind the scope belongs to, and its plain token. */
    public static function token(User $user, string $scope = AiRunToken::SCOPE_CHAT, ?Model $target = null, array $job = []): string
    {
        $kind = match ($scope) {
            AiRunToken::SCOPE_OBRADI_MEAL => 'meal_parse',
            AiRunToken::SCOPE_OBRADI_STRENGTH => 'strength_parse',
            default => 'chat',
        };
        $row = AiJob::factory()->for($user)->create($job + ['kind' => $kind, 'status' => 'running']);

        return RunTokens::mint($row, $scope, $target);
    }

    /** One JSON-RPC request to /mcp. */
    public static function call(string $token, string $method, array $params = [], array $headers = []): TestResponse
    {
        return test()->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::PROTOCOL,
        ] + $headers)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => ++self::$ids, 'method' => $method] + ($params === [] ? [] : ['params' => $params]));
    }

    /** tools/call; returns the result block ({content, isError}). */
    public static function tool(string $token, string $name, array $arguments = []): array
    {
        $response = self::call($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $response->assertOk();

        return (array) $response->json('result');
    }

    /** tools/call that must succeed; returns the decoded JSON the model reads. */
    public static function read(string $token, string $name, array $arguments = []): array
    {
        $result = self::tool($token, $name, $arguments);
        expect($result['isError'] ?? null)->toBeFalse($result['content'][0]['text'] ?? 'no text');

        return json_decode((string) $result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** tools/call that must fail; returns the error text the model reads. */
    public static function error(string $token, string $name, array $arguments = []): string
    {
        $result = self::tool($token, $name, $arguments);
        expect($result['isError'] ?? null)->toBeTrue();

        return (string) $result['content'][0]['text'];
    }

    /** @return list<string> the tool names tools/list shows this token */
    public static function toolNames(string $token): array
    {
        $response = self::call($token, 'tools/list');
        $response->assertOk();

        return array_map(fn ($t) => $t['name'], $response->json('result.tools'));
    }

    /** The same answer the payload gives, through a JSON round trip (as the model reads it). */
    public static function json(array $payload): array
    {
        return json_decode((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
    }
}
