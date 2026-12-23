<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of user data is its owner's alone: only the owner may view, change or delete it. Nobody
 * gets an exception.
 *
 * viewAny and create are true because lists and new rows are already confined to the signed-in
 * user by the UserScope global scope and the creating hook.
 */
abstract class OwnedPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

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
        return $this->owns($user, $model);
    }

    public function restore(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    public function forceDelete(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    protected function owns(User $user, Model $model): bool
    {
        $owner = $model->getAttribute('user_id');

        return $owner !== null && (int) $owner === (int) $user->getKey();
    }
}
