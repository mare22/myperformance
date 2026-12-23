<?php

namespace App\Models\Scopes;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Every query on a user-owned model sees one user's rows: the user named with actingAs() (jobs,
 * commands, the MCP server), otherwise the authenticated user. With neither it sees nothing: the
 * scope fails closed, so a query nobody scoped can never return everyone's data.
 *
 * Explicit escapes, all visible at the call site:
 *   UserScope::actingAs($user, fn () => ...)   code outside a request, per user
 *   Model::forUser($user)                       one named user's rows (BelongsToUser)
 *   Model::acrossUsers()                        every user's rows (maintenance only)
 */
final class UserScope implements Scope
{
    private static ?int $actingAs = null;

    /**
     * Run $callback with queries scoped to $user (and new rows owned by them), then restore
     * whatever was in effect before - nested calls and exceptions included.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function actingAs(User|int $user, Closure $callback): mixed
    {
        $previous = self::$actingAs;
        self::$actingAs = $user instanceof User ? (int) $user->getKey() : $user;

        try {
            return $callback();
        } finally {
            self::$actingAs = $previous;
        }
    }

    /**
     * Whose rows queries see right now, or null when nobody is in context.
     *
     * Only a user the guard has already authenticated counts (the auth middleware does that before
     * any controller or route binding runs). The scope never authenticates anyone itself: a query
     * must not be what reads the session or logs a remember-me cookie in.
     */
    public static function userId(): ?int
    {
        if (self::$actingAs !== null) {
            return self::$actingAs;
        }

        if (! Auth::hasUser()) {
            return null;
        }

        $id = Auth::id();

        return $id === null ? null : (int) $id;
    }

    public function apply(Builder $builder, Model $model): void
    {
        $id = self::userId();

        if ($id === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('user_id'), $id);
    }
}
