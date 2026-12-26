<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\ArgumentSchema;
use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Models\AiRunToken;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One tool of the app's MCP server. A tool is a thin wrapper over a payload
 * class the screens already use, so the model reads exactly the numbers the user sees, with their
 * caveats, freshness, filters and missing-vs-zero intact; it adds no arithmetic of its own.
 *
 * Every call, whatever the tool:
 * - runs as the run's user (AuthenticateMcpRun bound the McpRun and the user scope); a tool never
 *   takes a user, an email or a thread from the model - the closed schema refuses such a key;
 * - is refused unless the run's scope lists the tool (the server lists only those, too);
 * - counts against the run's budget (calls per minute, calls per run);
 * - has its arguments checked against the tool's own JSON schema before anything is read;
 * - answers JSON text, or a tool error `code: message` - never a stack trace; a tool that has pictures for
 *   the model (images()) adds each as a caption and MCP image content after the JSON;
 * - is logged: run, user, tool, duration, ok or the error code, the argument names and a short
 *   hash of the arguments (never their values: a meal sentence or a note is the user's own text).
 */
abstract class McpTool extends Tool
{
    /** Tool calls a run may make per minute, and in all (overridable in config/ai.php `mcp`). */
    public const CALLS_PER_MINUTE = 40;

    public const CALLS_PER_RUN = 150;

    /**
     * The largest answer a tool sends. Claude Code refuses an MCP result above ~25k tokens
     * (MAX_MCP_OUTPUT_TOKENS) and compact JSON is about 3 bytes a token, so 64 KB stays inside it.
     */
    public const MAX_RESULT_BYTES = 64_000;

    /** Scopes in which this tool exists. */
    abstract public function scopes(): array;

    /**
     * The JSON schema of the arguments: properties (closed with additionalProperties false).
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function properties(): array;

    /**
     * Do the work as the run's user and return what the model reads.
     *
     * @param  array<string, mixed>  $args  checked against the schema
     * @return array<string, mixed>
     */
    abstract protected function run(McpRun $run, array $args): array;

    /** @return list<string> */
    protected function required(): array
    {
        return [];
    }

    /**
     * The arguments as the model sent them, before the schema judges them: a tool that still takes
     * an older word for a value puts the present one in its place here.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function readArguments(array $args): array
    {
        return $args;
    }

    /**
     * Pictures to hand the model with this answer, after the JSON, each preceded by its caption:
     * [{caption, data (the raw bytes), mime}]. Read after run() (which may keep what it found).
     *
     * @param  array<string, mixed>  $result  what run() returned
     * @return list<array{caption: string, data: string, mime: string}>
     */
    protected function images(McpRun $run, array $result): array
    {
        return [];
    }

    /** A write tool changes data (and runs in one transaction). */
    public function writes(): bool
    {
        return false;
    }

    /** The full input schema, closed. */
    public function inputSchema(): array
    {
        $properties = $this->properties();
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass : $properties, 'additionalProperties' => false];
        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }

        return $schema;
    }

    public function toArray(): array
    {
        $write = $this->writes();

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $this->inputSchema(),
            'annotations' => [
                'title' => $this->title(),
                'readOnlyHint' => ! $write,
                'destructiveHint' => false,
                'idempotentHint' => ! $write,
                'openWorldHint' => false,
            ],
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $started = hrtime(true);
        $args = $this->readArguments($request->all());
        $run = app()->bound(McpRun::class) ? app(McpRun::class) : null;
        $error = null;
        $sent = [];
        try {
            if ($run === null) {
                throw ToolError::of('unauthenticated', 'This call has no run behind it.');
            }
            if (! in_array($run->scope(), $this->scopes(), true)) {
                throw ToolError::of('not_in_scope', "The tool {$this->name()} is not available in this run.");
            }
            $this->budget($run);
            if (($problem = ArgumentSchema::problem($this->inputSchema(), $args)) !== null) {
                throw ToolError::of('invalid_arguments', $problem);
            }
            $result = $this->writes()
                ? DB::transaction(fn () => $this->run($run, $args))
                : $this->run($run, $args);
            $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $limit = (int) config('ai.mcp.max_result_bytes', self::MAX_RESULT_BYTES);
            if (strlen($json) > $limit) {
                throw ToolError::of('result_too_large', sprintf(
                    'The answer is %d KB, above the %d KB a tool may send. %s',
                    intdiv(strlen($json), 1024), intdiv($limit, 1024), $this->tooLargeHint()));
            }
            $sent = $this->images($run, $result);
            if ($sent === []) {
                return Response::text($json);
            }
            $parts = [Response::text($json)];
            foreach ($sent as $image) {
                $parts[] = Response::text($image['caption']);
                $parts[] = Response::image($image['data'], $image['mime']);
            }

            return Response::make($parts);
        } catch (Throwable $e) {
            $error = self::toolError($e);

            return Response::error($error->toText());
        } finally {
            $this->log($run, $args, $started, $error, $sent);
        }
    }

    /** What narrows this tool's answer (the result_too_large error says it). */
    protected function tooLargeHint(): string
    {
        return 'Ask again with a narrower window, a smaller limit or a more specific view.';
    }

    /** Context of the run's user (today in their time zone, their week start). */
    protected function context(McpRun $run): Context
    {
        return Context::for($run->user);
    }

    /** Raise the run's counters, or refuse: too many calls this minute, or in this run. */
    private function budget(McpRun $run): void
    {
        $tokenId = (int) $run->token->getKey();
        $perMinute = (int) config('ai.mcp.calls_per_minute', self::CALLS_PER_MINUTE);
        $perRun = (int) config('ai.mcp.calls_per_run', self::CALLS_PER_RUN);
        $key = "mcp-tool-calls:{$tokenId}";
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            throw ToolError::of('rate_limited', 'Too many tool calls this minute. Answer with what you already have, or wait before the next call.');
        }
        RateLimiter::hit($key, 60);
        // through the model: the user scope (the token's user) holds this write too
        $counted = AiRunToken::query()->whereKey($tokenId)->where('tool_calls', '<', $perRun)
            ->update(['tool_calls' => DB::raw('tool_calls + 1'), 'last_used_at' => now()]);
        if ($counted === 0) {
            throw ToolError::of('run_budget_spent', "This run has used its {$perRun} tool calls. Answer with what you already have.");
        }
    }

    /** Any failure as the error the model reads: anticipated codes as they are, the rest generic. */
    public static function toolError(Throwable $e): ToolError
    {
        if ($e instanceof ToolError) {
            return $e;
        }
        if ($e instanceof StrengthError) {
            return ToolError::of($e->errorCode, $e->getMessage(), $e->extra);
        }
        if ($e instanceof HttpResponseException) {
            $response = $e->getResponse();
            $body = json_decode((string) $response->getContent(), true);
            $code = is_array($body) ? (string) ($body['code'] ?? 'refused') : 'refused';
            $details = is_array($body) ? array_diff_key($body, ['code' => 1, 'message' => 1]) : [];

            return ToolError::of($code, is_array($body) && isset($body['message']) ? (string) $body['message'] : 'The write was refused.', $details);
        }
        if ($e instanceof ValidationException) {
            return ToolError::of('invalid', 'The arguments are not valid.', ['errors' => $e->errors()]);
        }
        if ($e instanceof ModelNotFoundException) {
            return ToolError::of('not_found', 'No such record for this user.');
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 404) {
            return ToolError::of('not_found', 'No such record for this user.');
        }
        report($e);

        return ToolError::of('internal_error', 'The tool failed on the server; nothing was written. Try once more, or answer without it and say what is missing.');
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<array{caption: string, data: string, mime: string}>  $images
     */
    private function log(?McpRun $run, array $args, int $started, ?ToolError $error, array $images = []): void
    {
        Log::info('MCP tool call', [
            'run' => $run?->runId(),
            'user' => $run?->user->getKey(),
            'scope' => $run?->scope(),
            'tool' => $this->name(),
            'ms' => (int) round((hrtime(true) - $started) / 1e6),
            'ok' => $error === null,
            'error' => $error?->errorCode,
            'args' => array_values(array_map('strval', array_keys($args))),
            'args_hash' => $args === [] ? null : substr(hash('sha256', (string) json_encode($args)), 0, 12),
            // how many pictures went with the answer and their size, never what they show
            'images' => count($images),
            'image_bytes' => array_sum(array_map(fn (array $i) => strlen($i['data']), $images)),
        ]);
    }
}
