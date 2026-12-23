<?php

use App\Http\Controllers\Plans\PlanController;
use App\Http\Controllers\Plans\PlanImportController;
use Illuminate\Support\Facades\Route;

/*
| The plan API, under /api/v1/plan (included from routes/api.php).
| Behind auth:sanctum and the global gate (a temporary password to replace); every query
| goes through the user scope, so another user's id is a 404. Creates take a client_id
| (idempotent), edits merge field by field and answer 409 when `version` is stale. Races have
| neither column: a create is idempotent by the race itself, an edit is checked by `updated_at`.
*/

$id = '[0-9]{1,18}';

Route::middleware('auth:sanctum')->prefix('plan')->name('api.v1.plan.')->group(function () use ($id) {
    Route::get('/', [PlanController::class, 'show'])->name('show');
    Route::get('/season', [PlanController::class, 'season'])->name('season');

    Route::patch('/sessions/{session}', [PlanController::class, 'updateSession'])->where('session', $id)->name('sessions.update');
    Route::get('/sessions/{session}/trace', [PlanController::class, 'trace'])->where('session', $id)->name('sessions.trace');

    Route::post('/events', [PlanController::class, 'storeEvent'])->name('events.store');
    Route::patch('/events/{event}', [PlanController::class, 'updateEvent'])->where('event', $id)->name('events.update');
    Route::delete('/events/{event}', [PlanController::class, 'destroyEvent'])->where('event', $id)->name('events.destroy');

    Route::get('/races', [PlanController::class, 'races'])->name('races.index');
    Route::post('/races', [PlanController::class, 'storeRace'])->name('races.store');
    Route::patch('/races/{race}', [PlanController::class, 'updateRace'])->where('race', $id)->name('races.update');
    Route::delete('/races/{race}', [PlanController::class, 'destroyRace'])->where('race', $id)->name('races.destroy');

    // a plan brought in as text: checked (dry_run) and saved; the limit is its own (the prefix)
    Route::get('/template', [PlanImportController::class, 'template'])->name('template.show');
    Route::post('/import', [PlanImportController::class, 'store'])->middleware('throttle:30,1,plan-import')->name('import.store');
});
