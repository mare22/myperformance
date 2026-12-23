<?php

use App\Http\Controllers\Nutrition\DiaryController;
use App\Http\Controllers\Nutrition\FoodController;
use App\Http\Controllers\Nutrition\MealController;
use App\Http\Controllers\Nutrition\MealPlanController;
use App\Http\Controllers\Nutrition\PhotoController;
use App\Http\Controllers\Nutrition\RecipeController;
use Illuminate\Support\Facades\Route;

/*
| The nutrition API, under /api/v1/nutrition (included from routes/api.php).
| Every route is behind auth:sanctum and the global gate (a temporary
| password to replace); every query goes through the user scope, so a list never shows
| another user's rows and another user's id is a 404. Creates take a client_id (idempotent),
| edits merge field by field and answer 409 when `updated_at` is stale.
*/

$id = '[0-9]{1,18}';

Route::middleware('auth:sanctum')->prefix('nutrition')->name('api.v1.nutrition.')->group(function () use ($id) {
    Route::get('/diary', [DiaryController::class, 'today'])->name('diary.today');
    Route::get('/diary/{date}', [DiaryController::class, 'show'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('diary.show');
    Route::get('/stats', [DiaryController::class, 'stats'])->name('stats');

    Route::post('/meals', [MealController::class, 'store'])->name('meals.store');
    Route::post('/meals/copy-slot', [MealController::class, 'copySlot'])->name('meals.copy-slot');
    Route::patch('/meals/{meal}', [MealController::class, 'update'])->where('meal', $id)->name('meals.update');
    Route::delete('/meals/{meal}', [MealController::class, 'destroy'])->where('meal', $id)->name('meals.destroy');
    Route::post('/meals/{meal}/photos', [MealController::class, 'attachPhotos'])->where('meal', $id)->name('meals.photos.store');
    Route::patch('/meal-items/{item}', [MealController::class, 'updateItem'])->where('item', $id)->name('meal-items.update');
    Route::delete('/meal-items/{item}', [MealController::class, 'destroyItem'])->where('item', $id)->name('meal-items.destroy');

    Route::get('/foods', [FoodController::class, 'index'])->name('foods.index');
    Route::get('/foods/search', [FoodController::class, 'search'])->name('foods.search');
    Route::get('/foods/suggestions', [FoodController::class, 'suggestions'])->name('foods.suggestions');
    Route::get('/foods/barcode/{code}', [FoodController::class, 'barcode'])->where('code', '[0-9]{4,14}')->name('foods.barcode');
    Route::post('/foods', [FoodController::class, 'store'])->name('foods.store');
    Route::get('/foods/{food}', [FoodController::class, 'show'])->where('food', $id)->name('foods.show');
    Route::patch('/foods/{food}', [FoodController::class, 'update'])->where('food', $id)->name('foods.update');
    Route::delete('/foods/{food}', [FoodController::class, 'destroy'])->where('food', $id)->name('foods.destroy');
    Route::post('/foods/{food}/restore', [FoodController::class, 'restore'])->where('food', $id)->name('foods.restore');
    Route::post('/foods/{food}/copy', [FoodController::class, 'copy'])->where('food', $id)->name('foods.copy');
    Route::put('/foods/{food}/favourite', [FoodController::class, 'favourite'])->where('food', $id)->name('foods.favourite');
    Route::delete('/foods/{food}/favourite', [FoodController::class, 'unfavourite'])->where('food', $id)->name('foods.unfavourite');

    Route::get('/recipes', [RecipeController::class, 'index'])->name('recipes.index');
    Route::post('/recipes', [RecipeController::class, 'store'])->name('recipes.store');
    Route::get('/recipes/{recipe}', [RecipeController::class, 'show'])->where('recipe', $id)->name('recipes.show');
    Route::patch('/recipes/{recipe}', [RecipeController::class, 'update'])->where('recipe', $id)->name('recipes.update');
    Route::delete('/recipes/{recipe}', [RecipeController::class, 'destroy'])->where('recipe', $id)->name('recipes.destroy');
    Route::put('/recipes/{recipe}/wish', [RecipeController::class, 'wish'])->where('recipe', $id)->name('recipes.wish');
    Route::delete('/recipes/{recipe}/wish', [RecipeController::class, 'unwish'])->where('recipe', $id)->name('recipes.unwish');

    Route::get('/plan', [MealPlanController::class, 'show'])->name('plan.show');
    Route::post('/plan/entries', [MealPlanController::class, 'storeEntry'])->name('plan.entries.store');
    Route::delete('/plan/entries/{entry}', [MealPlanController::class, 'destroyEntry'])->where('entry', $id)->name('plan.entries.destroy');
    Route::post('/plan/wishes', [MealPlanController::class, 'storeWish'])->name('plan.wishes.store');
    Route::delete('/plan/wishes/{wish}', [MealPlanController::class, 'destroyWish'])->where('wish', $id)->name('plan.wishes.destroy');

    Route::get('/shopping', [MealPlanController::class, 'shopping'])->name('shopping.show');
    Route::post('/shopping/regenerate', [MealPlanController::class, 'regenerate'])->name('shopping.regenerate');
    Route::post('/shopping/items', [MealPlanController::class, 'storeItem'])->name('shopping.items.store');
    Route::patch('/shopping/items/{item}', [MealPlanController::class, 'updateItem'])->where('item', $id)->name('shopping.items.update');
    Route::delete('/shopping/items/{item}', [MealPlanController::class, 'destroyItem'])->where('item', $id)->name('shopping.items.destroy');
});

/*
| Photos (/api/v1/photos): an upload (multipart) that a meal takes
| later, the bytes served to their owner only - never a storage link or a public URL - the kind
| (the dish or a nutrition label) and delete. Another user's id is a 404. Uploads are throttled
| per user on top of the edge's rate limit.
*/
Route::middleware('auth:sanctum')->prefix('photos')->name('api.v1.photos.')->group(function () use ($id) {
    Route::post('/', [PhotoController::class, 'store'])->middleware('throttle:30,1')->name('store');
    Route::get('/{photo}', [PhotoController::class, 'show'])->where('photo', $id)->name('show');
    Route::patch('/{photo}', [PhotoController::class, 'update'])->where('photo', $id)->name('update');
    Route::delete('/{photo}', [PhotoController::class, 'destroy'])->where('photo', $id)->name('destroy');
});
