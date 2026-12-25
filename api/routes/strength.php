<?php

use App\Http\Controllers\Strength\ExerciseController;
use App\Http\Controllers\Strength\Lookup;
use App\Http\Controllers\Strength\OverviewController;
use App\Http\Controllers\Strength\SessionController;
use App\Http\Controllers\Strength\StatsController;
use Illuminate\Support\Facades\Route;

/*
| The strength API, under /api/v1/strength (included from routes/api.php).
| Every route is behind auth:sanctum and the global gate (a temporary
| password to replace) and goes through the user scope: another user's row is a 404. A row
| in a path is its server id or the client_id the device minted when it created it.
*/

Route::middleware('auth:sanctum')->prefix('strength')->name('api.v1.strength.')->group(function () {
    $id = Lookup::PATTERN;

    Route::get('/overview', [OverviewController::class, 'show'])->name('overview');
    Route::put('/muscles/pins', [OverviewController::class, 'pins'])->name('muscles.pins');

    Route::get('/exercises', [ExerciseController::class, 'index'])->name('exercises.index');
    Route::get('/exercises/{exercise}/progress', [ExerciseController::class, 'progress'])->where('exercise', $id)->name('exercises.progress');

    Route::post('/sessions', [SessionController::class, 'store'])->name('sessions.store');
    Route::patch('/sessions/{session}', [SessionController::class, 'update'])->where('session', $id)->name('sessions.update');
    Route::put('/sessions/{session}/exercises', [SessionController::class, 'replace'])->where('session', $id)->name('sessions.exercises.replace');
    Route::delete('/sessions/{session}', [SessionController::class, 'destroy'])->where('session', $id)->name('sessions.destroy');

    Route::get('/activities/{activity}', [StatsController::class, 'activity'])->where('activity', '[0-9]{1,18}')->name('activities.show');
});
