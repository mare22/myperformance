<?php

namespace App\Models\Concerns;

use App\Models\Builders\SharedOrOwnedBuilder;
use App\Models\Scopes\SharedOrOwnedScope;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A catalogue row that is either shared (user_id null) or one user's own.
 *
 * Reads see shared rows plus the user in context (SharedOrOwnedScope).
 *
 * A new row fails closed, like BelongsToUser: when the code never mentions user_id, the row
 * belongs to the user in context, because null here means "everyone reads it". A shared row is
 * made on purpose, with the key present: forceFill(['user_id' => null]) (or the factory's
 * shared() state); no policy lets a request make one. With nobody in context and no user_id
 * given, the row stays null: maintenance code seeding the catalogue.
 *
 * A shared row is read by everyone, so it changes only on purpose: inside editingShared(), which
 * only maintenance from the console, with nobody signed in, may enter. Outside it a
 * model update or delete of a shared row throws, and a write through a query reaches the user's
 * own rows only (SharedOrOwnedBuilder). Retire a shared row (archived_at) rather than delete it:
 * other users' rows point at it (a portion on it refuses the delete).
 *
 * @mixin Model
 */
trait SharedOrOwned
{
    /** Inside editingShared() (per model class). */
    protected static bool $editingSharedRows = false;

    public static function bootSharedOrOwned(): void
    {
        static::addGlobalScope(new SharedOrOwnedScope);

        static::creating(function (Model $model): void {
            if (! array_key_exists('user_id', $model->getAttributes()) && ($id = UserScope::userId()) !== null) {
                $model->setAttribute('user_id', $id);
            }
        });

        $refuseShared = function (Model $model): void {
            if ($model->getOriginal('user_id') === null && ! $model::isEditingShared()) {
                throw new AuthorizationException('A shared catalogue row changes only inside '.class_basename($model).'::editingShared().');
            }
        };
        static::updating($refuseShared);
        static::deleting($refuseShared);
    }

    /**
     * Run $callback with this catalogue's shared rows writable: a deliberate change to what every
     * user reads. Only the console may, with nobody in context (maintenance); a signed-in user
     * never.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws AuthorizationException
     */
    public static function editingShared(Closure $callback): mixed
    {
        if (UserScope::userId() !== null || ! app()->runningInConsole()) {
            throw new AuthorizationException('Only maintenance from the console changes the shared catalogue.');
        }

        $previous = static::$editingSharedRows;
        static::$editingSharedRows = true;
        try {
            return $callback();
        } finally {
            static::$editingSharedRows = $previous;
        }
    }

    public static function isEditingShared(): bool
    {
        return static::$editingSharedRows;
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return SharedOrOwnedBuilder<static>
     */
    public function newEloquentBuilder($query): SharedOrOwnedBuilder
    {
        return new SharedOrOwnedBuilder($query);
    }

    public function initializeSharedOrOwned(): void
    {
        if (! in_array('user_id', $this->guarded, true) && $this->guarded !== ['*']) {
            $this->guarded[] = 'user_id';
        }
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isShared(): bool
    {
        return $this->getAttribute('user_id') === null;
    }

    /** Only this user's own rows, no shared ones, whoever is in context. */
    public function scopeOwnedBy(Builder $query, User|int $user): void
    {
        $query->withoutGlobalScope(SharedOrOwnedScope::class)
            ->where($this->qualifyColumn('user_id'), $user instanceof User ? $user->getKey() : $user);
    }

    /** Shared rows plus this user's own, whoever is in context. */
    public function scopeVisibleTo(Builder $query, User|int $user): void
    {
        $id = $user instanceof User ? $user->getKey() : $user;
        $column = $this->qualifyColumn('user_id');

        $query->withoutGlobalScope(SharedOrOwnedScope::class)
            ->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $id));
    }

    /** The shared catalogue only. */
    public function scopeShared(Builder $query): void
    {
        $query->withoutGlobalScope(SharedOrOwnedScope::class)->whereNull($this->qualifyColumn('user_id'));
    }

    /** Every row of every user. Maintenance only; never on a request path. */
    public function scopeAcrossUsers(Builder $query): void
    {
        $query->withoutGlobalScope(SharedOrOwnedScope::class);
    }
}
