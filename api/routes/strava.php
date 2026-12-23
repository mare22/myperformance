<?php

use App\Http\Controllers\Strava\StravaController;
use App\Http\Controllers\Strava\StravaWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Strava, under /api/v1/strava (included from routes/api.php).
|
| The user's own link: behind auth:sanctum and the global gates; never takes a user id.
|
| The webhook is public on purpose (Strava has no session and signs nothing): its GET answers
| only to our verify token, its POST stores the event and changes nothing by itself; every
| destructive event is confirmed with Strava on the queue.
*/

// throttle:N,M keys by the signed-in user (by address for the webhook); each limit has its own
// prefix, or every unprefixed throttle of a user would share one counter (ThrottleKeysTest)
Route::middleware('auth:sanctum')->prefix('strava')->name('api.v1.strava.')->group(function () {
    Route::get('/', [StravaController::class, 'show'])->name('show');
    Route::post('/connect', [StravaController::class, 'connect'])->middleware('throttle:10,1,strava-connect')->name('connect');
    Route::post('/connect/complete', [StravaController::class, 'complete'])->middleware('throttle:10,1,strava-complete')->name('complete');
    Route::post('/sync', [StravaController::class, 'sync'])->middleware('throttle:12,60,strava-sync')->name('sync');
    Route::delete('/', [StravaController::class, 'disconnect'])->middleware('throttle:10,1,strava-disconnect')->name('disconnect');
});

Route::prefix('strava/webhook')->name('api.v1.strava.webhook.')->middleware('throttle:600,1,strava-webhook')->group(function () {
    Route::get('/', [StravaWebhookController::class, 'verify'])->name('verify');
    Route::post('/', [StravaWebhookController::class, 'receive'])->name('receive');
});
