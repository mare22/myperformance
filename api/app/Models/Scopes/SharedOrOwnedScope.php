<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * For catalogues a user extends with rows of their own (foods, food portions): a query sees the
 * shared rows (user_id null) plus the rows of the user in context (UserScope::userId()). With
 * nobody in context it sees the shared rows only - never another user's.
 */
final class SharedOrOwnedScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $column = $model->qualifyColumn('user_id');
        $id = UserScope::userId();

        if ($id === null) {
            $builder->whereNull($column);

            return;
        }

        $builder->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $id));
    }
}
