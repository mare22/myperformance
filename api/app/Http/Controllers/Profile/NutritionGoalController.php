<?php

namespace App\Http\Controllers\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Profile\NutritionGoalSettings;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's nutrition goal settings (Settings -> Profile and zones -> Nutrition goal).
 * Never takes a user id: the rows are the caller's own, through the user scope.
 */
class NutritionGoalController extends Controller
{
    /** GET /api/v1/profile/nutrition-goal */
    public function show(Request $request): JsonResponse
    {
        return response()->json(NutritionGoalSettings::show(Context::for($request->user())));
    }

    /** PUT /api/v1/profile/nutrition-goal {field?: value|null..., updated_at?}: 200, 409 `stale` or 422. */
    public function update(Request $request): JsonResponse
    {
        $ctx = Context::for($request->user());
        NutritionGoalSettings::put($ctx, Input::body($request));

        return response()->json(NutritionGoalSettings::show($ctx));
    }
}
