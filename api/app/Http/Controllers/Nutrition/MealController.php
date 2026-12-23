<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\MealWrites;
use App\Domain\Photos\PhotoWrites;
use App\Models\Meal;
use App\Models\MealItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Writes to the food log: meals (a food, a quick add, a recipe serving, a sentence), their edits,
 * moves, copies and deletes, and one item's amount. The {meal} and {item} bindings go through the
 * user scope: another user's id is a 404.
 */
class MealController extends NutritionController
{
    /** POST /api/v1/nutrition/meals */
    public function store(Request $request): JsonResponse
    {
        return MealWrites::create($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/nutrition/meals/{meal} - slot, time, local_date (move), note */
    public function update(Request $request, Meal $meal): JsonResponse
    {
        return MealWrites::update($this->ctx($request), $meal, Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/meals/{meal} */
    public function destroy(Request $request, Meal $meal): JsonResponse
    {
        return MealWrites::delete($this->ctx($request), $meal)->response();
    }

    /** POST /api/v1/nutrition/meals/{meal}/photos - put uploaded photos on a meal that exists */
    public function attachPhotos(Request $request, Meal $meal): JsonResponse
    {
        return PhotoWrites::addToMeal($this->ctx($request), $meal, Input::body($request))->response();
    }

    /** POST /api/v1/nutrition/meals/copy-slot - e.g. yesterday's breakfast into today */
    public function copySlot(Request $request): JsonResponse
    {
        return MealWrites::copySlot($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/nutrition/meal-items/{item} */
    public function updateItem(Request $request, MealItem $item): JsonResponse
    {
        return MealWrites::updateItem($this->ctx($request), $item, Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/meal-items/{item} */
    public function destroyItem(Request $request, MealItem $item): JsonResponse
    {
        return MealWrites::deleteItem($this->ctx($request), $item)->response();
    }
}
