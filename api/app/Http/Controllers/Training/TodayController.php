<?php

namespace App\Http\Controllers\Training;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\TodayPayload;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/training/today - the Today screen. */
class TodayController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(TodayPayload::build(Context::for($request->user())));
    }
}
