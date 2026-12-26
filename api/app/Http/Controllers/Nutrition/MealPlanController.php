<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Payloads\MealPlanPayload;
use App\Domain\Nutrition\Payloads\ShoppingPayload;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\PlanWrites;
use App\Domain\Nutrition\Writes\ShoppingWrites;
use App\Models\MealPlanEntry;
use App\Models\MealPlanWish;
use App\Models\ShoppingListItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The meal plan, the wish list and the shopping list. Another user's id is a 404. */
class MealPlanController extends NutritionController
{
    /** GET /api/v1/nutrition/plan?week=YYYY-MM-DD (any day of the week; default this week) */
    public function show(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return response()->json(MealPlanPayload::build($ctx, $this->queryDate($request, 'week', $ctx)));
    }

    /** POST /api/v1/nutrition/plan/entries */
    public function storeEntry(Request $request): JsonResponse
    {
        return PlanWrites::addEntry($this->ctx($request), Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/plan/entries/{entry} */
    public function destroyEntry(Request $request, MealPlanEntry $entry): JsonResponse
    {
        return PlanWrites::deleteEntry($this->ctx($request), $entry)->response();
    }

    /** POST /api/v1/nutrition/plan/wishes */
    public function storeWish(Request $request): JsonResponse
    {
        return PlanWrites::addWish($this->ctx($request), Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/plan/wishes/{wish} */
    public function destroyWish(Request $request, MealPlanWish $wish): JsonResponse
    {
        return PlanWrites::deleteWish($this->ctx($request), $wish)->response();
    }

    /** GET /api/v1/nutrition/shopping?week=YYYY-MM-DD */
    public function shopping(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return response()->json(ShoppingPayload::build($ctx, $this->queryDate($request, 'week', $ctx)));
    }

    /** POST /api/v1/nutrition/shopping/regenerate */
    public function regenerate(Request $request): JsonResponse
    {
        return ShoppingWrites::regenerate($this->ctx($request), Input::body($request))->response();
    }

    /** POST /api/v1/nutrition/shopping/items */
    public function storeItem(Request $request): JsonResponse
    {
        return ShoppingWrites::add($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/nutrition/shopping/items/{item} */
    public function updateItem(Request $request, ShoppingListItem $item): JsonResponse
    {
        return ShoppingWrites::update($this->ctx($request), $item, Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/shopping/items/{item} */
    public function destroyItem(Request $request, ShoppingListItem $item): JsonResponse
    {
        return ShoppingWrites::delete($this->ctx($request), $item)->response();
    }
}
