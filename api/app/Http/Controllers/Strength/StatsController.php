<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\ActivityStrengthPayload;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Statistika -> Snaga's weeks, and the strength block of one activity. */
class StatsController extends Controller
{
    /** GET /api/v1/strength/weeks?weeks=52&end= */
    public function weeks(Request $request): JsonResponse
    {
        return response()->json(WeeksPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/strength/activities/{activity} - another user's activity is a 404 */
    public function activity(Request $request, Activity $activity): JsonResponse
    {
        return response()->json(ActivityStrengthPayload::build(Context::for($request->user()), $activity));
    }
}
