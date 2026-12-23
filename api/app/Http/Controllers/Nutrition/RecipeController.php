<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Payloads\RecipesPayload;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\PlanWrites;
use App\Domain\Nutrition\Writes\RecipeWrites;
use App\Models\Recipe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Recepti: the recipe book and the heart (a wish for next week). Another user's id is a 404. */
class RecipeController extends NutritionController
{
    /** GET /api/v1/nutrition/recipes */
    public function index(Request $request): JsonResponse
    {
        return response()->json(RecipesPayload::list($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/nutrition/recipes/{recipe} */
    public function show(Request $request, Recipe $recipe): JsonResponse
    {
        return response()->json(RecipesPayload::detail($this->ctx($request), $recipe));
    }

    /** POST /api/v1/nutrition/recipes */
    public function store(Request $request): JsonResponse
    {
        return RecipeWrites::create($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/nutrition/recipes/{recipe} */
    public function update(Request $request, Recipe $recipe): JsonResponse
    {
        return RecipeWrites::update($this->ctx($request), $recipe, Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/recipes/{recipe} - retires it (archived) */
    public function destroy(Request $request, Recipe $recipe): JsonResponse
    {
        return RecipeWrites::archive($this->ctx($request), $recipe)->response();
    }

    /** PUT /api/v1/nutrition/recipes/{recipe}/wish - the heart: wish it for next week */
    public function wish(Request $request, Recipe $recipe): JsonResponse
    {
        return PlanWrites::addWish($this->ctx($request), ['recipe_id' => $recipe->getKey()] + Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/recipes/{recipe}/wish */
    public function unwish(Request $request, Recipe $recipe): JsonResponse
    {
        return PlanWrites::deleteWishForRecipe($this->ctx($request), $recipe)->response();
    }
}
