<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The exercise picker. */
class ExerciseController extends Controller
{
    /** GET /api/v1/strength/exercises?q=&limit= */
    public function index(Request $request): JsonResponse
    {
        return response()->json(ExerciseSearchPayload::search(Context::for($request->user()), $request->query()));
    }
}
