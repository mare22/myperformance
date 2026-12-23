<?php

namespace App\Policies;

use App\Models\Exercise;
use App\Models\User;

/**
 * The global exercise catalogue: everyone signed in reads it. No request changes it (no create,
 * update or delete ability exists, so the gate denies them); maintenance code writes its rows.
 */
class ExercisePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Exercise $exercise): bool
    {
        return true;
    }
}
