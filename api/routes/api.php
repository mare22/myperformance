<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', HealthController::class)->name('api.v1.health');

    require __DIR__.'/account.php';
    require __DIR__.'/profile.php';
    require __DIR__.'/training.php';
    require __DIR__.'/nutrition.php';
    require __DIR__.'/strength.php';
    require __DIR__.'/maps.php';
    require __DIR__.'/ai-api.php';
    require __DIR__.'/plans.php';
    require __DIR__.'/wellness.php';
    require __DIR__.'/strava.php';
    require __DIR__.'/sources.php';
    require __DIR__.'/push.php';
});
