<?php

use App\Http\Controllers\Ai\ProcessingController;
use App\Http\Controllers\Ai\ProposalController;
use App\Http\Controllers\Ai\RunController;
use App\Http\Controllers\Ai\SettingsController;
use App\Http\Controllers\Ai\ThreadController;
use App\Http\Controllers\Strength\Lookup;
use Illuminate\Support\Facades\Route;

/*
| The AI API for the signed-in user, under /api/v1/ai (included from routes/api.php).
| Every route is behind auth:sanctum and the global gate (a temporary
| password to replace) and reads through the user scope: another user's thread, run, proposal,
| meal or session is a 404. The MCP server and mp-agent's events callback are routes/ai.php.
*/

Route::middleware('auth:sanctum')->prefix('ai')->name('api.v1.ai.')->group(function () {
    $id = '[0-9]{1,18}';
    $ref = Lookup::PATTERN;

    Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::put('/settings/secret', [SettingsController::class, 'secret'])->name('settings.secret');
    Route::delete('/settings/secret', [SettingsController::class, 'forgetSecret'])->name('settings.secret.destroy');
    Route::post('/settings/test', [SettingsController::class, 'test'])->name('settings.test');

    Route::get('/threads', [ThreadController::class, 'index'])->name('threads.index');
    Route::post('/threads', [ThreadController::class, 'store'])->name('threads.store');
    Route::get('/threads/{thread}', [ThreadController::class, 'show'])->where('thread', $id)->name('threads.show');
    Route::patch('/threads/{thread}', [ThreadController::class, 'update'])->where('thread', $id)->name('threads.update');
    Route::post('/threads/{thread}/messages', [ThreadController::class, 'send'])->where('thread', $id)->name('threads.messages.store');
    Route::post('/threads/{thread}/regenerate', [ThreadController::class, 'regenerate'])->where('thread', $id)->name('threads.regenerate');

    Route::get('/runs/{run}', [RunController::class, 'show'])->where('run', $id)->name('runs.show');
    Route::get('/runs/{run}/stream', [RunController::class, 'stream'])->where('run', $id)->name('runs.stream');
    Route::delete('/runs/{run}', [RunController::class, 'cancel'])->where('run', $id)->name('runs.cancel');

    Route::get('/processing', [ProcessingController::class, 'index'])->name('processing.index');
    Route::post('/processing/all', [ProcessingController::class, 'all'])->name('processing.all');
    Route::post('/processing/meals/{meal}', [ProcessingController::class, 'meal'])->where('meal', $ref)->name('processing.meals.store');
    Route::post('/processing/strength/{session}', [ProcessingController::class, 'strength'])->where('session', $ref)->name('processing.strength.store');

    Route::get('/proposals', [ProposalController::class, 'index'])->name('proposals.index');
    Route::get('/proposals/{proposal}', [ProposalController::class, 'show'])->where('proposal', $id)->name('proposals.show');
    Route::post('/proposals/{proposal}/accept', [ProposalController::class, 'accept'])->where('proposal', $id)->name('proposals.accept');
    Route::post('/proposals/{proposal}/reject', [ProposalController::class, 'reject'])->where('proposal', $id)->name('proposals.reject');
});
