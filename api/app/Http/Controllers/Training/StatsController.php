<?php

namespace App\Http\Controllers\Training;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\EfficiencyPayload;
use App\Domain\Training\Payloads\LoadPayload;
use App\Domain\Training\Payloads\VolumePayload;
use App\Domain\Training\Payloads\ZonesPayload;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Statistics screens: volume, load lanes, zones over time, efficiency. */
class StatsController extends Controller
{
    /** GET /api/v1/training/stats/volume */
    public function volume(Request $request): JsonResponse
    {
        return response()->json(VolumePayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/stats/load */
    public function load(Request $request): JsonResponse
    {
        return response()->json(LoadPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/stats/zones */
    public function zones(Request $request): JsonResponse
    {
        return response()->json(ZonesPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/training/stats/efficiency */
    public function efficiency(Request $request): JsonResponse
    {
        return response()->json(EfficiencyPayload::build(Context::for($request->user()), $request->query()));
    }
}
