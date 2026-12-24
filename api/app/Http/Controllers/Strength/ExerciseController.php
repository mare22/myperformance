<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Strength\Payloads\ProgressPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\UserExercise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The exercise picker, and one exercise's screen of the Strength page. */
class ExerciseController extends Controller
{
    /** GET /api/v1/strength/exercises?q=&limit= */
    public function index(Request $request): JsonResponse
    {
        return response()->json(ExerciseSearchPayload::search(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/strength/exercises/{exercise}/progress?offset=&limit= - another user's exercise is a 404 */
    public function progress(Request $request, string $exercise): JsonResponse
    {
        $entry = Lookup::find(UserExercise::class, $exercise);

        return response()->json(ProgressPayload::build(Context::for($request->user()), $entry, $request->query()));
    }
}
