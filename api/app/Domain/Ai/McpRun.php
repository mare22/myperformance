<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Scopes\UserScope;
use App\Models\User;

/**
 * The run an MCP request belongs to, as its bearer token says (AuthenticateMcpRun binds it in the
 * container for that one request). The user here is the only user any tool reads or writes as:
 * nothing the model sends - a user id, an email, a thread id - can change it.
 */
final class McpRun
{
    public function __construct(
        public readonly AiRunToken $token,
        public readonly User $user,
        public readonly AiJob $job,
    ) {}

    /**
     * Run $callback as this run's user: every query sees that user's rows, every new row is theirs
     * (UserScope::actingAs). The user is the token's, resolved by RunTokens::resolve - never an id
     * from the request.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public function within(\Closure $callback): mixed
    {
        return UserScope::actingAs($this->user, $callback);
    }

    public function scope(): string
    {
        return (string) $this->token->scope;
    }

    /** obradi_meal: the one meal this run may cost. */
    public function mealId(): ?int
    {
        return $this->token->meal_id === null ? null : (int) $this->token->meal_id;
    }

    /** obradi_strength: the one gym session this run may parse. */
    public function strengthSessionId(): ?int
    {
        return $this->token->strength_session_id === null ? null : (int) $this->token->strength_session_id;
    }

    public function runId(): int
    {
        return (int) $this->job->getKey();
    }

    public function chatThreadId(): ?int
    {
        return $this->job->chat_thread_id === null ? null : (int) $this->job->chat_thread_id;
    }
}
