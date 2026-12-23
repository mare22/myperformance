<?php

namespace App\Providers;

use App\Console\Commands\E2eUserCommand;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * The Horizon dashboard is for the signed-in account of the person who runs the instance,
     * never for a browser check's throwaway (mp:e2e-user) and never for a guest. Its routes are on
     * the "web" group, so the middleware every route gets (a temporary password to replace) has
     * already answered before this gate is asked; an account with two-factor on passed its
     * challenge when it signed in.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => $user instanceof User
            && ! E2eUserCommand::isThrowaway($user->email));
    }
}
