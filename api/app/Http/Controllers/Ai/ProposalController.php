<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\ProposalDecisions;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\PlanProposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plan and meal plan changes the coach proposed, waiting for Prihvati or Odbij.
 * Nothing changes in a plan until the athlete accepts here.
 */
class ProposalController extends Controller
{
    /** GET /api/v1/ai/proposals?status=pending|accepted|rejected|superseded|all&thread_id= */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['proposals' => ProposalDecisions::list($request->user(), $request->query())]);
    }

    /** GET /api/v1/ai/proposals/{proposal} */
    public function show(Request $request, string $proposal): JsonResponse
    {
        return response()->json(['proposal' => ProposalDecisions::view(self::find($proposal), Context::for($request->user()))]);
    }

    /** POST /api/v1/ai/proposals/{proposal}/accept */
    public function accept(Request $request, string $proposal): JsonResponse
    {
        return response()->json(ProposalDecisions::accept($request->user(), self::find($proposal)));
    }

    /** POST /api/v1/ai/proposals/{proposal}/reject - {note?} */
    public function reject(Request $request, string $proposal): JsonResponse
    {
        return response()->json(ProposalDecisions::reject($request->user(), self::find($proposal), $request->all()));
    }

    private static function find(string $id): PlanProposal
    {
        /** @var PlanProposal */
        return PlanProposal::query()->whereKey((int) $id)->firstOrFail();
    }
}
