<?php

namespace App\Http\Controllers\Training;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\EffortHistoryPayload;
use App\Domain\Training\Payloads\RecordsPayload;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Records screen: personal bests, one distance's history, races with predictions. */
class RecordsController extends Controller
{
    /** GET /api/v1/training/records */
    public function index(Request $request): JsonResponse
    {
        return response()->json(RecordsPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/records/efforts?name=5k */
    public function efforts(Request $request): JsonResponse
    {
        return response()->json(EffortHistoryPayload::build(Context::for($request->user()), $request->query()));
    }
}
