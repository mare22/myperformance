<?php

namespace App\Models\Concerns;

use App\Models\Builders\OwnedBuilder;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A model whose every row belongs to one user (user_id not null).
 *
 * - Reads go through UserScope: the authenticated user's rows, or the user named with
 *   UserScope::actingAs(); nothing at all when nobody is in context.
 * - A new row with no user_id takes the user in context.
 * - user_id is never mass assignable (it is in $guarded): set it through a relation
 *   ($user->userExercises()->create()), forceFill, or the context.
 *
 * Children reference their parent through (parent_id, user_id) composite foreign keys, so the
 * database refuses a row that points at another user's parent; a trigger on every such table
 * refuses a change of user_id ({table}_user_id_immutable).
 * - Every write through a query applies the scope (OwnedBuilder), forceDelete() included.
 *
 * @mixin Model
 */
trait BelongsToUser
{
    public static function bootBelongsToUser(): void
    {
        static::addGlobalScope(new UserScope);

        static::creating(function (Model $model): void {
            if ($model->getAttribute('user_id') === null && ($id = UserScope::userId()) !== null) {
                $model->setAttribute('user_id', $id);
            }
        });
    }

    public function initializeBelongsToUser(): void
    {
        if (! in_array('user_id', $this->guarded, true) && $this->guarded !== ['*']) {
            $this->guarded[] = 'user_id';
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return OwnedBuilder<static>
     */
    public function newEloquentBuilder($query): OwnedBuilder
    {
        return new OwnedBuilder($query);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** One named user's rows, whoever is in context (jobs, commands). */
    public function scopeForUser(Builder $query, User|int $user): void
    {
        $query->withoutGlobalScope(UserScope::class)
            ->where($this->qualifyColumn('user_id'), $user instanceof User ? $user->getKey() : $user);
    }

    /** Every user's rows. Maintenance only (derive over all users); never on a request path. */
    public function scopeAcrossUsers(Builder $query): void
    {
        $query->withoutGlobalScope(UserScope::class);
    }
}
