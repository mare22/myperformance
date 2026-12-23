<?php

use App\Http\Controllers\Training\ActivityController;
use App\Http\Controllers\Training\RecordsController;
use App\Http\Controllers\Training\StatsController;
use App\Http\Controllers\Training\TodayController;
use Illuminate\Support\Facades\Route;

/*
| The training read API, under /api/v1/training (included from routes/api.php).
| Every route is behind auth:sanctum and the global gate (a temporary
| password to replace); every query goes through the user scope, so a list never shows
| another user's rows and another user's activity id is a 404. Read-only: GET only.
*/

Route::middleware('auth:sanctum')->prefix('training')->name('api.v1.training.')->group(function () {
    Route::get('/today', TodayController::class)->name('today');

    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::get('/activities/calendar', [ActivityController::class, 'calendar'])->name('activities.calendar');
    // an id Postgres' bigint can hold (at most 18 digits are always in range): a longer one is a
    // 404 here, never a query that fails with "out of range" (a 500)
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->where('activity', '[0-9]{1,18}')->name('activities.show');
    Route::patch('/activities/{activity}', [ActivityController::class, 'update'])->where('activity', '[0-9]{1,18}')->name('activities.update');
    Route::get('/activities/{activity}/streams', [ActivityController::class, 'streams'])->where('activity', '[0-9]{1,18}')->name('activities.streams');

    Route::get('/stats/volume', [StatsController::class, 'volume'])->name('stats.volume');
    Route::get('/stats/load', [StatsController::class, 'load'])->name('stats.load');
    Route::get('/stats/zones', [StatsController::class, 'zones'])->name('stats.zones');
    Route::get('/stats/efficiency', [StatsController::class, 'efficiency'])->name('stats.efficiency');

    Route::get('/records', [RecordsController::class, 'index'])->name('records.index');
    Route::get('/records/efforts', [RecordsController::class, 'efforts'])->name('records.efforts');
});
