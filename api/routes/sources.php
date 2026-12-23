<?php

use App\Http\Controllers\Sources\SourcesController;
use Illuminate\Support\Facades\Route;

/*
| Activity sources, under /api/v1/sources (included from routes/api.php).
|
| The user's own source: behind auth:sanctum and the global gates; never takes a user id. The
| overview of both providers, and Garmin's actions (Strava's stay under /api/v1/strava).
*/

// each throttle has its own prefix, or every unprefixed throttle of a user would share one counter
Route::middleware('auth:sanctum')->prefix('sources')->name('api.v1.sources.')->group(function () {
    Route::get('/', [SourcesController::class, 'show'])->name('show');
    Route::post('/garmin', [SourcesController::class, 'connectGarmin'])->middleware('throttle:6,1,sources-garmin-connect')->name('garmin.connect');
    Route::put('/garmin/key', [SourcesController::class, 'replaceGarminKey'])->middleware('throttle:6,1,sources-garmin-key')->name('garmin.key');
    Route::post('/garmin/sync', [SourcesController::class, 'syncGarmin'])->middleware('throttle:12,60,sources-garmin-sync')->name('garmin.sync');
    Route::delete('/garmin', [SourcesController::class, 'disconnectGarmin'])->middleware('throttle:10,1,sources-garmin-disconnect')->name('garmin.disconnect');
});
