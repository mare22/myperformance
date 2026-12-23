<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Model;

/**
 * The builder of a shared-or-owned catalogue (foods, food portions; SharedOrOwned). Its read
 * scope shows the shared rows (user_id null) beside the user's own, and a write through a query
 * fires no model event, so every write here reaches the user's own rows only: a user's
 * `Food::query()->whereKey($shared)->update(...)` or `->delete()` changes nothing that is shared.
 *
 * The shared catalogue changes only on purpose: Food::editingShared(fn () => ...), which only
 * maintenance from the console, with nobody signed in, may call.
 *
 * @template TModel of Model
 *
 * @extends OwnedBuilder<TModel>
 */
class SharedOrOwnedBuilder extends OwnedBuilder
{
    /** @param  array<string, mixed>  $values */
    public function update(array $values)
    {
        $this->ownRowsOnly();

        return parent::update($values);
    }

    public function delete()
    {
        $this->ownRowsOnly();

        return parent::delete();
    }

    public function forceDelete()
    {
        $this->ownRowsOnly();

        return parent::forceDelete();
    }

    /** @param  array<string, mixed>  $extra */
    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->ownRowsOnly();

        return parent::increment($column, $amount, $extra);
    }

    /** @param  array<string, mixed>  $extra */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->ownRowsOnly();

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->ownRowsOnly();

        return parent::incrementEach($columns, $extra);
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->ownRowsOnly();

        return parent::decrementEach($columns, $extra);
    }

    public function touch($column = null)
    {
        $this->ownRowsOnly();

        return parent::touch($column);
    }

    /** Leave shared rows out of this write, unless the code is inside editingShared(). */
    private function ownRowsOnly(): void
    {
        $model = $this->getModel();
        if (! $model::isEditingShared()) {
            $this->whereNotNull($model->qualifyColumn('user_id'));
        }
    }
}
