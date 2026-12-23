<?php

namespace App\Http\Middleware;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\RunTokens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The only way into the MCP server (/mcp, routes/ai.php): a per-run bearer token
 * (App\Domain\Ai\RunTokens). A missing, malformed, unknown, revoked or expired token, a run that
 * is no longer queued or running, or a deleted user is a 401 with one body for every reason (the
 * reason goes to the log, never to the caller). With a good token the request runs as the token's
 * user - McpRun::within (UserScope::actingAs), so every query sees that user's rows and no one else's - and the
 * run (McpRun: user, run, scope, target) is bound in the container for the tools. There is no
 * session, no cookie and no other guard on this route.
 *
 * A token also has an HTTP budget (REQUESTS_PER_MINUTE, any MCP method), beside the tools' own
 * per-run budget, so a runaway client is a 429 before it is load.
 */
class AuthenticateMcpRun
{
    public const REQUESTS_PER_MINUTE = 120;

    public function handle(Request $request, Closure $next): Response
    {
        [$run, $reason] = RunTokens::resolve($request->bearerToken());
        if ($run === null) {
            // the peer that connected to mp-nginx (MP_PEER_ADDR), not one rewritten from X-Forwarded-For
            Log::warning('MCP request refused', ['reason' => $reason, 'ip' => $request->server('MP_PEER_ADDR') ?: $request->ip()]);

            return self::unauthorized();
        }

        $key = 'mcp-http:'.$run->token->getKey();
        $limit = (int) config('ai.mcp.requests_per_minute', self::REQUESTS_PER_MINUTE);
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            Log::warning('MCP request rate limited', ['run' => $run->runId(), 'user' => $run->user->getKey()]);

            return new JsonResponse([
                'jsonrpc' => '2.0', 'id' => null,
                'error' => ['code' => -32000, 'message' => 'Too many requests for this run.'],
            ], 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        app()->instance(McpRun::class, $run);
        try {
            // the token's user, never an id from the request (McpRun::within)
            return $run->within(fn () => $next($request));
        } finally {
            app()->forgetInstance(McpRun::class);
        }
    }

    public static function unauthorized(): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0', 'id' => null,
            'error' => ['code' => -32001, 'message' => 'Unauthorized.'],
        ], 401, ['WWW-Authenticate' => 'Bearer realm="mcp", error="invalid_token"']);
    }
}
