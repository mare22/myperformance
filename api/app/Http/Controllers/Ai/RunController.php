<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\Runs\RunControl;
use App\Domain\Ai\Runs\RunStream;
use App\Domain\Ai\Runs\RunViews;
use App\Http\Controllers\Controller;
use App\Models\AiJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One run: its state, its live events (SSE) and its cancel. Another
 * user's run is a 404.
 */
class RunController extends Controller
{
    /** GET /api/v1/ai/runs/{run} */
    public function show(string $run): JsonResponse
    {
        return response()->json(['run' => RunViews::run(self::find($run))]);
    }

    /** GET /api/v1/ai/runs/{run}/stream (Last-Event-ID or ?last_event_id=) */
    public function stream(Request $request, string $run): StreamedResponse
    {
        $id = $request->header('Last-Event-ID');
        if ($id === null || $id === '') {
            $id = $request->query('last_event_id');
        }

        // the browser tab's own id (sessionStorage): a tab following the run again ends its old
        // stream and may wait a moment for its place, never past the caps (RunStream)
        $tab = $request->header('X-MP-Stream-Tab') ?? $request->query('tab');

        return RunStream::response(self::find($run), is_string($id) ? $id : null, is_string($tab) ? $tab : null);
    }

    /** DELETE /api/v1/ai/runs/{run} - 202 with the run (it ends when the worker has stopped it) */
    public function cancel(string $run): JsonResponse
    {
        return response()->json(['run' => RunViews::run(RunControl::cancel(self::find($run)))], 202);
    }

    private static function find(string $id): AiJob
    {
        /** @var AiJob */
        return AiJob::query()->whereKey((int) $id)->firstOrFail();
    }
}
