<?php

namespace App\Http\Controllers\Training;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Training\ActivityEdits;
use App\Domain\Training\Payloads\ActivitiesPayload;
use App\Domain\Training\Payloads\ActivityPayload;
use App\Domain\Training\Payloads\CalendarPayload;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\StreamChart;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The activity feed, its month view and one activity. The {activity}
 * binding goes through the user scope: another user's id is a 404.
 */
class ActivityController extends Controller
{
    /** GET /api/v1/training/activities */
    public function index(Request $request): JsonResponse
    {
        return response()->json(ActivitiesPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/activities/calendar?month=YYYY-MM */
    public function calendar(Request $request): JsonResponse
    {
        return response()->json(CalendarPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/activities/{activity} */
    public function show(Request $request, Activity $activity): JsonResponse
    {
        return response()->json(ActivityPayload::build(Context::for($request->user()), $activity, $request->query()));
    }

    /** GET /api/v1/training/activities/{activity}/streams?points=600 - the chart series */
    public function streams(Request $request, Activity $activity): JsonResponse
    {
        return response()->json(StreamChart::payload(Context::for($request->user()), $activity, $request->query()));
    }

    /** PATCH /api/v1/training/activities/{activity} {name?, distance_m?, elevation_gain_m?}: an indoor session corrected */
    public function update(Request $request, Activity $activity): JsonResponse
    {
        return ActivityEdits::update(Context::for($request->user()), $activity, Input::body($request))->response();
    }
}
