<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The Eloquent builder of every user-owned model (BelongsToUser) and shared-or-owned catalogue
 * (SharedOrOwnedBuilder): every write it runs goes through the global scopes, as update() and
 * delete() already do.
 *
 * Laravel's own forceDelete() runs the bare query, and incrementEach(), decrementEach(),
 * updateFrom() and updateOrInsert() are forwarded to it unscoped, so `Meal::query()->forceDelete()`
 * would empty the table for every user. Here forceDelete() and the two each-methods apply the
 * scopes; the other two are refused (a model or update() says what it means).
 *
 * A model's own save() and delete() use a builder without scopes keyed by the row, which this
 * leaves exactly as it was.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class OwnedBuilder extends Builder
{
    /** Delete for good the rows this query sees (scopes applied, soft deletes ignored only by withTrashed()). */
    public function forceDelete()
    {
        return $this->toBase()->delete();
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        return $this->toBase()->incrementEach($columns, $this->addUpdatedAtColumn($extra));
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        return $this->toBase()->decrementEach($columns, $this->addUpdatedAtColumn($extra));
    }

    /** @param  array<string, mixed>  $values */
    public function updateFrom(array $values): never
    {
        throw new LogicException('updateFrom() skips the user scope; use update() or a model.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): never
    {
        throw new LogicException('updateOrInsert() skips the user scope; use updateOrCreate() or a model.');
    }
}
