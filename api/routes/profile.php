<?php

use App\Http\Controllers\Profile\AboutController;
use App\Http\Controllers\Profile\NutritionGoalController;
use App\Http\Controllers\Profile\TrainingController;
use Illuminate\Support\Facades\Route;

/*
| The athlete's profile, under /api/v1/profile (included from routes/api.php): the "About me" text
| the coach reads, the anchors and zone sets the training analytics judge by, and the nutrition
| goal's settings. Behind auth:sanctum and the global gates; no route takes a user id - every
| row is the caller's own. The text is replaced whole and answers 409 when `version` is stale;
| anchors and the goal merge field by field and answer 409 when `updated_at` is stale; a zone
| set (`hr` or `pace`) is written whole, and deleted by its valid_from date.
*/

Route::middleware('auth:sanctum')->prefix('profile')->name('api.v1.profile.')->group(function () {
    Route::get('/about', [AboutController::class, 'show'])->name('about.show');
    Route::put('/about', [AboutController::class, 'update'])->middleware('throttle:30,1,profile-about')->name('about.update');

    Route::get('/training', [TrainingController::class, 'show'])->name('training.show');
    Route::put('/anchors', [TrainingController::class, 'anchors'])->middleware('throttle:30,1,profile-anchors')->name('anchors.update');
    Route::put('/zones/{kind}', [TrainingController::class, 'zones'])->whereIn('kind', ['hr', 'pace'])
        ->middleware('throttle:30,1,profile-zones')->name('zones.update');
    Route::delete('/zones/{kind}/{valid_from}', [TrainingController::class, 'deleteZones'])->whereIn('kind', ['hr', 'pace'])
        ->where('valid_from', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->middleware('throttle:30,1,profile-zones')->name('zones.destroy');

    Route::get('/nutrition-goal', [NutritionGoalController::class, 'show'])->name('nutrition-goal.show');
    Route::put('/nutrition-goal', [NutritionGoalController::class, 'update'])->middleware('throttle:30,1,profile-nutrition-goal')->name('nutrition-goal.update');
});
