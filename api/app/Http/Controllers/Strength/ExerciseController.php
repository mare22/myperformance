<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\ExerciseHistoryPayload;
use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\UserExercise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The exercise picker and one movement's history. {exercise} is an entry of
 * the user's exercise book: id or client_id.
 */
class ExerciseController extends Controller
{
    /** GET /api/v1/strength/exercises?q=&limit= */
    public function index(Request $request): JsonResponse
    {
        return response()->json(ExerciseSearchPayload::search(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/strength/exercises/{exercise}?offset=&limit= */
    public function show(Request $request, string $exercise): JsonResponse
    {
        return response()->json(ExerciseHistoryPayload::build(Context::for($request->user()), Lookup::find(UserExercise::class, $exercise), $request->query()));
    }
}
