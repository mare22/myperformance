<?php

use App\Http\Controllers\Wellness\WellnessController;
use Illuminate\Support\Facades\Route;

/*
| The wellness API, under /api/v1/wellness (included from routes/api.php): the morning check-in,
| session RPE, the journal and Za upis. Behind auth:sanctum and
| the global gates; every query goes through the user scope, so another user's id is a 404.
| A check-in is addressed by its date and a rating by its activity (a repeated PUT is the same
| write); a journal entry is created with a client_id; edits merge field by field and answer 409
| when `version` is stale.
*/

$id = '[0-9]{1,18}';
$date = '[0-9]{4}-[0-9]{2}-[0-9]{2}';

Route::middleware('auth:sanctum')->prefix('wellness')->name('api.v1.wellness.')->group(function () use ($id, $date) {
    Route::get('/checkin', [WellnessController::class, 'checkinToday'])->name('checkin.today');
    Route::get('/checkin/{date}', [WellnessController::class, 'checkin'])->where('date', $date)->name('checkin.show');
    Route::put('/checkin/{date}', [WellnessController::class, 'putCheckin'])->where('date', $date)->name('checkin.update');
    Route::delete('/checkin/{date}', [WellnessController::class, 'deleteCheckin'])->where('date', $date)->name('checkin.destroy');
    Route::get('/checkins', [WellnessController::class, 'checkins'])->name('checkins.index');

    Route::get('/rpe', [WellnessController::class, 'rpeList'])->name('rpe.index');
    Route::get('/rpe/{activity}', [WellnessController::class, 'rpe'])->where('activity', $id)->name('rpe.show');
    Route::put('/rpe/{activity}', [WellnessController::class, 'putRpe'])->where('activity', $id)->name('rpe.update');
    Route::delete('/rpe/{activity}', [WellnessController::class, 'deleteRpe'])->where('activity', $id)->name('rpe.destroy');

    Route::get('/journal', [WellnessController::class, 'journal'])->name('journal.index');
    Route::post('/journal', [WellnessController::class, 'storeEntry'])->name('journal.store');
    Route::patch('/journal/{entry}', [WellnessController::class, 'updateEntry'])->where('entry', $id)->name('journal.update');
    Route::delete('/journal/{entry}', [WellnessController::class, 'destroyEntry'])->where('entry', $id)->name('journal.destroy');

    Route::get('/inbox', [WellnessController::class, 'inbox'])->name('inbox.show');
    Route::put('/inbox/{kind}/{ident}', [WellnessController::class, 'closeItem'])
        ->where(['kind' => 'activity|checkin', 'ident' => "{$id}|{$date}"])->name('inbox.close');
    Route::delete('/inbox/{kind}/{ident}', [WellnessController::class, 'reopenItem'])
        ->where(['kind' => 'activity|checkin', 'ident' => "{$id}|{$date}"])->name('inbox.reopen');
});
