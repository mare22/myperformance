<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Payloads\DiaryPayload;
use App\Domain\Nutrition\Payloads\StatsPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The food diary (one day) and Statistics -> Nutrition. */
class DiaryController extends NutritionController
{
    /** GET /api/v1/nutrition/diary - today */
    public function today(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return response()->json(DiaryPayload::build($ctx, $ctx->today));
    }

    /** GET /api/v1/nutrition/diary/{date} */
    public function show(Request $request, string $date): JsonResponse
    {
        return response()->json(DiaryPayload::build($this->ctx($request), $this->date($date)));
    }

    /** GET /api/v1/nutrition/stats?range=12w */
    public function stats(Request $request): JsonResponse
    {
        return response()->json(StatsPayload::build($this->ctx($request), $request->query()));
    }
}
