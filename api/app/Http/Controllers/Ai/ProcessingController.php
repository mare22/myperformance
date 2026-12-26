<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\AiError;
use App\Domain\Ai\Processing;
use App\Domain\Ai\Runs\RunViews;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Strength\Lookup;
use App\Models\AiJob;
use App\Models\Enums\AiJobStatus;
use App\Models\Meal;
use App\Models\StrengthSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "Process" button: process one waiting meal or gym sentence with the AI, or
 * all of a day's. {meal} and {session} are the server id or the client_id; another user's is a
 * 404.
 */
class ProcessingController extends Controller
{
    /** GET /api/v1/ai/processing - the runs waiting or running, and those that ended in the last day */
    public function index(): JsonResponse
    {
        $runs = AiJob::query()->whereIn('kind', Processing::KINDS)
            ->where(fn ($q) => $q->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])
                ->orWhere('created_at', '>=', now()->subDay()))
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['runs' => $runs->map(fn (AiJob $j) => RunViews::run($j))->values()->all()]);
    }

    /** POST /api/v1/ai/processing/meals/{meal} - {answer?}: 202 new run, 200 the run already there */
    public function meal(Request $request, string $meal): JsonResponse
    {
        return self::enqueue($request, Lookup::find(Meal::class, $meal));
    }

    /** POST /api/v1/ai/processing/strength/{session} - {answer?} */
    public function strength(Request $request, string $session): JsonResponse
    {
        return self::enqueue($request, Lookup::find(StrengthSession::class, $session));
    }

    /** POST /api/v1/ai/processing/all - {date?, kinds?: [meals, strength]} */
    public function all(Request $request): JsonResponse
    {
        $done = Processing::enqueueAll($request->user(), $request->all());

        return response()->json([
            'runs' => array_map(fn (AiJob $j) => RunViews::run($j->refresh()), $done['runs']),
            'existing' => array_map(fn (AiJob $j) => RunViews::run($j), $done['existing']),
            'skipped' => $done['skipped'],
        ], $done['runs'] === [] ? 200 : 202);
    }

    private static function enqueue(Request $request, Meal|StrengthSession $item): JsonResponse
    {
        $answer = $request->input('answer');
        if ($answer !== null && ! is_string($answer)) {
            throw AiError::field('answer', 'text', 'The answer is text.');
        }
        [$run, $existing] = Processing::enqueue($request->user(), $item, $answer);

        return response()->json(['run' => RunViews::run($run->refresh()), 'existing' => $existing], $existing ? 200 : 202);
    }
}
