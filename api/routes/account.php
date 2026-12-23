<?php

use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

/*
| Accounts, under /api/v1 (included from routes/api.php). Login, logout, two-factor and password
| endpoints are Fortify's, also under /api/v1 (config/fortify.php).
|
| Every route here is behind auth:sanctum. Turning two-factor off is in routes/web.php, beside
| Fortify's routes that turn it on.
*/

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [UserController::class, 'show'])->name('api.v1.user.show');
    Route::patch('/user', [UserController::class, 'update'])->name('api.v1.user.update');
    Route::post('/user/onboarding', [UserController::class, 'completeOnboarding'])
        ->middleware('throttle:30,1,user-onboarding')->name('api.v1.user.onboarding.complete');
});
