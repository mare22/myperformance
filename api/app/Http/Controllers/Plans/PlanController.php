<?php

namespace App\Http\Controllers\Plans;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Plans\LifeEvents;
use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\Payloads\SeasonPayload;
use App\Domain\Plans\Races;
use App\Domain\Plans\WorkoutTrace;
use App\Domain\Plans\Writes\PlanWrites;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\LifeEvent;
use App\Models\PlanSession;
use App\Models\Race;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plan, Sezona, the season's life events and the races. Thin: the payloads
 * and writes live in App\Domain\Plans. Every read and write goes through the user scope; another user's id
 * is a 404 at route-model binding and changes nothing.
 */
class PlanController extends Controller
{
    private function ctx(Request $request): Context
    {
        return Context::for($request->user());
    }

    /** GET /api/v1/plan?plan=&week=&date= */
    public function show(Request $request): JsonResponse
    {
        return response()->json(PlanPayload::build($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/plan/season?plan=&until= */
    public function season(Request $request): JsonResponse
    {
        return response()->json(SeasonPayload::build($this->ctx($request), $request->query()));
    }

    /** PATCH /api/v1/plan/sessions/{session} */
    public function updateSession(Request $request, PlanSession $session): JsonResponse
    {
        return PlanWrites::update($this->ctx($request), $session, Input::body($request))->response();
    }

    /**
     * GET /api/v1/plan/sessions/{session}/trace?activity= - the HR of one of the session's
     * activities against its target band. Both go through the user scope (another user's is a 404).
     */
    public function trace(Request $request, PlanSession $session): JsonResponse
    {
        $id = $request->query('activity');
        abort_unless(is_string($id) && ctype_digit($id) && strlen($id) <= 18, 422, 'activity');
        $activity = Activity::query()->findOrFail((int) $id);

        return response()->json(WorkoutTrace::build($this->ctx($request), $session, $activity));
    }

    /** POST /api/v1/plan/events */
    public function storeEvent(Request $request): JsonResponse
    {
        return LifeEvents::create($this->ctx($request), Input::body($request))->response();
    }

    /** PATCH /api/v1/plan/events/{event} */
    public function updateEvent(Request $request, LifeEvent $event): JsonResponse
    {
        return LifeEvents::update($this->ctx($request), $event, Input::body($request))->response();
    }

    /** DELETE /api/v1/plan/events/{event} */
    public function destroyEvent(LifeEvent $event): JsonResponse
    {
        return LifeEvents::delete($event)->response();
    }

    /** GET /api/v1/plan/races */
    public function races(Request $request): JsonResponse
    {
        return response()->json(Races::list($this->ctx($request)));
    }

    /** POST /api/v1/plan/races */
    public function storeRace(Request $request): JsonResponse
    {
        return Races::create(Input::body($request))->response();
    }

    /** PATCH /api/v1/plan/races/{race} */
    public function updateRace(Request $request, Race $race): JsonResponse
    {
        return Races::update($race, Input::body($request))->response();
    }

    /** DELETE /api/v1/plan/races/{race} */
    public function destroyRace(Race $race): JsonResponse
    {
        return Races::delete($race)->response();
    }
}
