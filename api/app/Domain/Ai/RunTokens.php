<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Enums\AiJobStatus;
use App\Models\Meal;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The per-run MCP token: minted by the job that starts a run,
 * checked on every /mcp request, revoked when the run ends.
 *
 *     $plain = RunTokens::mint($job, AiRunToken::SCOPE_OBRADI_MEAL, $meal);   // hand to mp-agent only
 *     ...
 *     RunTokens::revoke($job);                                               // in a finally
 *
 * - 256 random bits, `mpr_` + base64url (47 characters). Only its SHA-256 is stored; the plain
 *   token is returned once and must live only in the job's memory and the agent's one child
 *   process (never logged, never in a queue payload, never on disk).
 * - Bound to the job's user, the job (the run id) and a scope: `chat` (read tools and the two
 *   proposal tools), `obradi_meal` (cost the one meal it names), `obradi_strength` (parse the one
 *   gym session it names). The target is a same-user foreign key: a meal of another user cannot
 *   even be stored on the token.
 * - Valid while: not revoked, not past expires_at (at most TTL_MAX seconds after minting), the job
 *   is queued or running. Anything else is a 401 at /mcp.
 */
final class RunTokens
{
    /** How long a token lives unless the run ends first (15 minutes). */
    public const TTL_SECONDS = 900;

    public const TTL_MAX = 900;

    public const PREFIX = 'mpr_';

    /** What a plain token looks like: the prefix and 43 base64url characters (32 bytes). */
    public const PATTERN = '/^mpr_[A-Za-z0-9_-]{43}$/';

    /** The ai_jobs.kind each scope belongs to (a token's scope must fit its job). */
    private const KINDS = [
        AiRunToken::SCOPE_CHAT => ['chat'],
        AiRunToken::SCOPE_OBRADI_MEAL => ['meal_parse'],
        AiRunToken::SCOPE_OBRADI_STRENGTH => ['strength_parse'],
    ];

    /**
     * Mint a token for one run. Returns the plain token (the only time it exists outside the agent).
     *
     * @param  Meal|StrengthSession|null  $target  obradi_meal: the meal; obradi_strength: the session; chat: null
     */
    public static function mint(AiJob $job, string $scope, ?Model $target = null, ?int $ttlSeconds = null): string
    {
        if (! in_array($scope, AiRunToken::SCOPES, true)) {
            throw new InvalidArgumentException("Unknown MCP scope [{$scope}].");
        }
        $kind = $job->kind instanceof \BackedEnum ? (string) $job->kind->value : (string) $job->kind;
        if (! in_array($kind, self::KINDS[$scope], true)) {
            throw new InvalidArgumentException("A {$kind} job cannot hold a {$scope} token.");
        }
        $userId = (int) $job->user_id;
        $mealId = null;
        $sessionId = null;
        if ($scope === AiRunToken::SCOPE_OBRADI_MEAL) {
            if (! $target instanceof Meal) {
                throw new InvalidArgumentException('An obradi_meal token names the meal it may cost.');
            }
            $mealId = (int) $target->getKey();
        } elseif ($scope === AiRunToken::SCOPE_OBRADI_STRENGTH) {
            if (! $target instanceof StrengthSession) {
                throw new InvalidArgumentException('An obradi_strength token names the session it may parse.');
            }
            $sessionId = (int) $target->getKey();
        } elseif ($target !== null) {
            throw new InvalidArgumentException('A chat token names no target.');
        }
        if ($target !== null && (int) $target->getAttribute('user_id') !== $userId) {
            throw new InvalidArgumentException('The target belongs to another user.');
        }
        $ttl = max(1, min($ttlSeconds ?? self::TTL_SECONDS, self::TTL_MAX));
        $plain = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        UserScope::actingAs($userId, fn () => AiRunToken::query()->create([
            'ai_job_id' => $job->getKey(),
            'token_hash' => hash('sha256', $plain),
            'scope' => $scope,
            'meal_id' => $mealId,
            'strength_session_id' => $sessionId,
            'expires_at' => now()->addSeconds($ttl),
        ]));

        return $plain;
    }

    /** Revoke every live token of a run (call it when the run ends, in a finally). */
    public static function revoke(AiJob $job): int
    {
        return UserScope::actingAs((int) $job->user_id, fn () => AiRunToken::query()
            ->where('ai_job_id', $job->getKey())->whereNull('revoked_at')
            ->update(['revoked_at' => now()]));
    }

    /**
     * The run a plain token stands for, or the reason it does not stand for one:
     * [McpRun, null] or [null, malformed|unknown|revoked|expired|run_inactive|user_gone].
     *
     * @return array{0: McpRun|null, 1: string|null}
     */
    public static function resolve(?string $plain): array
    {
        if ($plain === null || $plain === '') {
            return [null, 'missing'];
        }
        if (preg_match(self::PATTERN, $plain) !== 1) {
            return [null, 'malformed'];
        }
        $hash = hash('sha256', $plain);
        // The hash lookup is the authentication: no user is known before it, so this one read
        // goes past the user scope (as Sanctum's token lookup does). Everything after it runs as
        // the token's user.
        $row = DB::table('ai_run_tokens')->where('token_hash', $hash)->first(['id', 'user_id']);
        if ($row === null) {
            return [null, 'unknown'];
        }

        return UserScope::actingAs((int) $row->user_id, function () use ($row, $hash): array {
            /** @var AiRunToken|null $token */
            $token = AiRunToken::query()->with('aiJob')->find($row->id);
            if ($token === null || ! hash_equals((string) $token->token_hash, $hash)) {
                return [null, 'unknown'];
            }
            if ($token->revoked_at !== null) {
                return [null, 'revoked'];
            }
            if ($token->expires_at === null || $token->expires_at->isPast()) {
                return [null, 'expired'];
            }
            $job = $token->aiJob;
            if ($job === null || ! in_array($job->status, [AiJobStatus::Queued, AiJobStatus::Running], true)) {
                return [null, 'run_inactive'];
            }
            $user = User::query()->find((int) $row->user_id);
            if ($user === null) {
                return [null, 'user_gone'];
            }

            return [new McpRun($token, $user, $job), null];
        });
    }
}
