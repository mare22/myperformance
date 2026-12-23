<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Payloads\FoodSearchPayload;
use App\Domain\Nutrition\Payloads\FoodsPayload;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\FoodWrites;
use App\Models\Food;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Namirnice and the add flow's lookups. {food} resolves through the shared-or-owned scope: one's
 * own and the shared catalogue are found, another user's food is a 404; a shared food is
 * read-only (403 on a write) - editing it is a copy of one's own (POST foods/{food}/copy).
 */
class FoodController extends NutritionController
{
    /** GET /api/v1/nutrition/foods */
    public function index(Request $request): JsonResponse
    {
        return response()->json(FoodsPayload::list($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/nutrition/foods/search?q=&slot= */
    public function search(Request $request): JsonResponse
    {
        return response()->json(FoodSearchPayload::search($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/nutrition/foods/suggestions?slot= */
    public function suggestions(Request $request): JsonResponse
    {
        return response()->json(FoodSearchPayload::suggestions($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/nutrition/foods/barcode/{code} - own foods first, then the catalogue; 404 when unknown */
    public function barcode(Request $request, string $code): JsonResponse
    {
        $found = FoodSearchPayload::barcode($this->ctx($request), $code);

        return $found === null
            ? response()->json(['code' => 'not_found', 'message' => 'No food has this barcode.', 'barcode' => $code], 404)
            : response()->json($found);
    }

    /** GET /api/v1/nutrition/foods/{food} */
    public function show(Request $request, Food $food): JsonResponse
    {
        return response()->json(FoodsPayload::detail($this->ctx($request), $food));
    }

    /** POST /api/v1/nutrition/foods */
    public function store(Request $request): JsonResponse
    {
        return FoodWrites::create($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/nutrition/foods/{food} */
    public function update(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::update($this->ctx($request), $food, Input::body($request))->response();
    }

    /** POST /api/v1/nutrition/foods/{food}/copy - one's own copy of a shared food (copy on write), with an edit */
    public function copy(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::copy($this->ctx($request), $food, Input::body($request))->response();
    }

    /** DELETE /api/v1/nutrition/foods/{food} - retires it (archived) */
    public function destroy(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::archive($this->ctx($request), $food)->response();
    }

    /** POST /api/v1/nutrition/foods/{food}/restore */
    public function restore(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::archive($this->ctx($request), $food, false)->response();
    }

    /** PUT /api/v1/nutrition/foods/{food}/favourite */
    public function favourite(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::favourite($this->ctx($request), $food, true)->response();
    }

    /** DELETE /api/v1/nutrition/foods/{food}/favourite */
    public function unfavourite(Request $request, Food $food): JsonResponse
    {
        return FoodWrites::favourite($this->ctx($request), $food, false)->response();
    }
}
