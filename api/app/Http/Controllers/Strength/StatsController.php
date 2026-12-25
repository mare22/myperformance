<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\ActivityStrengthPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The strength block of one activity. */
class StatsController extends Controller
{
    /** GET /api/v1/strength/activities/{activity} - another user's activity is a 404 */
    public function activity(Request $request, Activity $activity): JsonResponse
    {
        return response()->json(ActivityStrengthPayload::build(Context::for($request->user()), $activity, cards: true));
    }
}
