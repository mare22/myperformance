<?php

use App\Http\Controllers\Push\PushController;
use Illuminate\Support\Facades\Route;

/*
| Web Push, under /api/v1/push (included from routes/api.php). The caller's own
| devices and morning notification; behind auth:sanctum and the global gates. A device id is
| 1-18 digits and the caller's own (route-model binding through the user scope: another user's
| id is a 404).
*/

Route::middleware('auth:sanctum')->prefix('push')->name('api.v1.push.')->group(function () {
    Route::get('/', [PushController::class, 'show'])->name('show');
    Route::post('/subscriptions', [PushController::class, 'subscribe'])->middleware('throttle:20,1,push-subscribe')->name('subscriptions.store');
    Route::post('/subscriptions/remove', [PushController::class, 'forget'])->middleware('throttle:20,1,push-forget')->name('subscriptions.remove');
    Route::delete('/subscriptions/{subscription}', [PushController::class, 'destroy'])->where('subscription', '[0-9]{1,18}')->name('subscriptions.destroy');
    Route::patch('/morning', [PushController::class, 'morning'])->name('morning.update');
    Route::get('/morning/preview', [PushController::class, 'preview'])->middleware('throttle:30,1,push-preview')->name('morning.preview');
    Route::post('/test', [PushController::class, 'test'])->middleware('throttle:5,1,push-test')->name('test');
});
