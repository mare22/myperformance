<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A catalogue row that is shared (user_id null) or one user's own (foods, food portions). Anyone
 * signed in reads the shared rows; a user's own rows are theirs alone. No request adds to or
 * changes the shared catalogue: that is the console's work (the mp:catalogue-* commands).
 *
 * create is a row of one's own (SharedOrOwned gives a new row the user in context).
 */
abstract class SharedCatalogPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Model $model): bool
    {
        return $this->isShared($model) || $this->owns($user, $model);
    }

    /** A row of one's own. */
    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->update($user, $model);
    }

    protected function isShared(Model $model): bool
    {
        return $model->getAttribute('user_id') === null;
    }

    protected function owns(User $user, Model $model): bool
    {
        $owner = $model->getAttribute('user_id');

        return $owner !== null && (int) $owner === (int) $user->getKey();
    }
}
