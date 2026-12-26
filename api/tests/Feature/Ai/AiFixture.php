<?php

namespace Tests\Feature\Ai;

use App\Domain\Ai\Agent\Hmac;
use App\Domain\Ai\Agent\RunCallbackKey;
use App\Models\AiJob;
use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the AI API tests (runs, chat, processing, proposals). A fake mp-agent (Http::fake on
 * its URL), the HMAC key in config, mp-agent's signed event batches posted to the callback, and
 * every log line kept so a test can prove a secret never reached one. Synthetic users and
 * synthetic credentials only; the real Anthropic API is never called.
 */
final class AiFixture
{
    public const HMAC_KEY = 'test-hmac-key-0123456789abcdefghijklmnopqrstuvwxyz';

    public const AGENT = 'http://mp-agent-test:8790';

    /** A credential-shaped string no provider ever issued. */
    public const API_KEY = 'sk-ant-api03-SYNTHETIC-test-key-never-real-0000000000000000';

    public const OAUTH = 'sk-ant-oat01-SYNTHETIC-test-token-never-real-000000000000000';

    /** @var list<string> */
    public static array $log = [];

    private static int $nonces = 0;

    /** Config for one test: the agent's URL and key, a Redis prefix of its own (events and stream counts), short SSE. */
    public static function boot(): void
    {
        $prefix = 'ai:test:'.Str::lower(Str::random(10)).':run:';
        config([
            'ai.agent.url' => self::AGENT,
            'ai.agent.hmac_keys' => [self::HMAC_KEY],
            'ai.agent.callback_peers' => ['127.0.0.1/32'],
            'ai.events.prefix' => $prefix,
            // the open streams' counts under the same prefix (cleanup removes both)
            'ai.sse.prefix' => $prefix.'sse:',
            'ai.sse.lifetime_s' => 2,
            'ai.sse.block_ms' => 50,
            'ai.sse.heartbeat_s' => 1,
        ]);
        Hmac::flush();
        self::agent();
        self::fakeAgent();
        self::$log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e): void {
            self::$log[] = $e->level.' '.$e->message.' '.json_encode($e->context);
        });
    }

    /** What the fake mp-agent answers to POST /runs (a closure may throw a ConnectionException). */
    public static ?\Closure $start = null;

    /** ... and to DELETE /runs/{id}. */
    public static ?\Closure $cancel = null;

    /**
     * The fake mp-agent: 202 to every run unless told otherwise, 202 to every cancel. Calling it
     * again changes the answers and keeps what was recorded so far.
     */
    public static function agent(int $startStatus = 202, array $startBody = ['accepted' => true], int $cancelStatus = 202, array $cancelBody = ['cancelled' => true]): void
    {
        self::$start = fn () => Http::response($startBody, $startStatus);
        self::$cancel = fn () => Http::response($cancelBody, $cancelStatus);
    }

    private static function fakeAgent(): void
    {
        Http::fake([
            self::AGENT.'/runs' => fn () => (self::$start)(),
            self::AGENT.'/runs/*' => fn () => (self::$cancel)(),
        ]);
    }

    /** Remove this test's Redis keys (its runs' streams, its open-stream counts and tab keys). */
    public static function cleanup(): void
    {
        $prefix = (string) config('database.redis.options.prefix', '');
        foreach ((array) Redis::connection()->keys((string) config('ai.events.prefix').'*') as $key) {
            Redis::connection()->del(str_starts_with((string) $key, $prefix) ? substr((string) $key, strlen($prefix)) : (string) $key);
        }
    }

    public static function user(array $attributes = []): User
    {
        return User::factory()->withTwoFactor()->create($attributes + ['timezone' => 'Europe/Belgrade', 'week_start' => 'monday', 'locale' => 'sr']);
    }

    /** The user's AI on, with a synthetic credential. */
    public static function enable(User $user, string $provider = 'api_key', ?float $budget = null): AiSetting
    {
        $s = AiSetting::factory()->for($user)->create([
            'provider' => $provider,
            'secret' => $provider === 'subscription' ? self::OAUTH : self::API_KEY,
            'secret_updated_at' => now(),
            'monthly_budget_usd' => $budget,
        ]);

        return $s;
    }

    /** @return list<array<string, mixed>> every POST /runs body the fake agent received */
    public static function starts(): array
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/runs'))
            ->map(fn ($pair) => json_decode($pair[0]->body(), true))->values()->all();
    }

    /** @return list<string> every DELETE /runs/{id} URL path */
    public static function cancels(): array
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === 'DELETE')
            ->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    /**
     * One signed batch from mp-agent, as agent/src/callback.mjs sends it.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public static function events(int $runId, int $seq, array $events, array $override = [], ?string $key = null, array $server = []): TestResponse
    {
        $body = (string) json_encode($override + ['run_id' => (string) $runId, 'seq' => $seq, 'events' => $events, 'done' => collect($events)->contains(fn ($e) => ($e['type'] ?? null) === 'result')]);
        $path = "/internal/ai/runs/{$runId}/events";
        $ts = (string) time();
        $nonce = 'nonce'.(++self::$nonces).Str::random(16);
        // as mp-agent signs a run's batches: with that run's own key (POST /runs callback_key)
        $sig = hash_hmac('sha256', Hmac::canonical('POST', $path, $ts, $nonce, $body), $key ?? RunCallbackKey::for($runId));

        return test()->call('POST', $path, [], [], [], $server + [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_MP_TIMESTAMP' => $ts,
            'HTTP_X_MP_NONCE' => $nonce,
            'HTTP_X_MP_SIGNATURE' => 'v1='.$sig,
        ], $body);
    }

    /** @return array<string, mixed> mp-agent's last event of a run */
    public static function result(array $override = []): array
    {
        return $override + [
            'type' => 'result',
            'status' => 'completed',
            'error_kind' => null,
            'stop_reason' => 'end_turn',
            'subtype' => 'success',
            'session_id' => 'sess-synthetic',
            'model' => 'claude-sonnet-5-5',
            'num_turns' => 2,
            'duration_ms' => 1200,
            'total_cost_usd' => 0.0123,
            'usage' => ['input_tokens' => 1500, 'output_tokens' => 220, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 100],
            'text' => 'Final text.',
            'tool_calls' => 1,
            'refused_tool_calls' => 0,
            'permission_denials' => 0,
        ];
    }

    /** A whole answer: text, one tool call, more text, the result. */
    public static function answer(int $runId, string $first = 'Gledam tvoju nedelju. ', string $second = 'Nedelja je dobro složena.'): void
    {
        self::events($runId, 1, [
            ['type' => 'text_delta', 'text' => $first, 'message_id' => 'msg_1'],
            ['type' => 'tool_start', 'id' => 'toolu_1', 'name' => 'mcp__mp__training_today', 'tool' => 'training_today', 'allowed' => true, 'args' => '{}'],
        ])->assertOk();
        self::events($runId, 2, [
            ['type' => 'tool_end', 'id' => 'toolu_1', 'name' => 'mcp__mp__training_today', 'tool' => 'training_today', 'ok' => true, 'error' => null, 'ms' => 210, 'chars' => 2400],
            ['type' => 'usage', 'message_id' => 'msg_1', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1000, 'output_tokens' => 40],
            ['type' => 'text_delta', 'text' => $second, 'message_id' => 'msg_2'],
            self::result(['text' => $first."\n\n".$second]),
        ])->assertOk();
    }

    /** The latest run of a user. */
    public static function lastRun(User $user): AiJob
    {
        return AiJob::forUser($user)->orderByDesc('id')->firstOrFail();
    }

    /**
     * Parse an SSE body into events.
     *
     * @return list<array{id: string|null, event: string|null, data: mixed}>
     */
    public static function sse(string $body): array
    {
        $out = [];
        foreach (preg_split("/\n\n/", $body) ?: [] as $chunk) {
            if (trim($chunk) === '' || str_starts_with(trim($chunk), ':') || str_starts_with(trim($chunk), 'retry:')) {
                continue;
            }
            $ev = ['id' => null, 'event' => null, 'data' => null];
            foreach (explode("\n", $chunk) as $line) {
                if (str_starts_with($line, 'id: ')) {
                    $ev['id'] = substr($line, 4);
                } elseif (str_starts_with($line, 'event: ')) {
                    $ev['event'] = substr($line, 7);
                } elseif (str_starts_with($line, 'data: ')) {
                    $ev['data'] = json_decode(substr($line, 6), true);
                }
            }
            $out[] = $ev;
        }

        return $out;
    }
}
