<?php

use App\Http\Controllers\Api\V1\TwoFactorController;
use Illuminate\Support\Facades\Route;

/*
| The SPA (web/) owns every page; nginx sends only /api, /sanctum and /mcp to Laravel.
| Fortify and Sanctum register their own routes on the web middleware group.
|
| Two-factor is the user's choice. Fortify's routes turn it on (behind a confirmed password);
| turning it off is the route below, which takes the password and a code in the request itself.
| It sits on the path, method and middleware of Fortify's own "disable" route and replaces it:
| this file is loaded after the package's routes, and the later route wins
| (OptionalTwoFactorTest pins that exactly one such route exists).
*/

Route::delete('/api/v1/user/two-factor-authentication', [TwoFactorController::class, 'destroy'])
    ->middleware(['auth:web', 'throttle:two-factor-off'])
    ->name('api.v1.user.two-factor.disable');
