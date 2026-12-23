<?php

namespace App\Http\Controllers\Plans;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Plans\Writes\PlanImport;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bringing in a training plan as text (App\Domain\Plans\Writes\PlanImport says what is checked
 * and what comes back). Never takes a user id: the plan is the caller's own.
 */
class PlanImportController extends Controller
{
    /** Refusals that are about the text itself, not about the plan read from it. */
    private const TEXT_REFUSALS = ['encoding', 'empty', 'too_long', 'too_many_lines', 'line_too_long', 'too_many_weeks', 'too_many_sessions', 'too_many_notes'];

    /** GET /api/v1/plan/template: {text, limits} - the shipped plan template. */
    public function template(): JsonResponse
    {
        return response()->json(['text' => PlanImport::template(), 'limits' => PlanImport::limits()]);
    }

    /**
     * POST /api/v1/plan/import {source_md, dry_run?}
     *
     * A check (`dry_run: true`) answers 200 with what the text is and every error and warning,
     * and writes nothing. A save answers 201 (a new plan) or 200 (a plan updated in place); a
     * plan with errors is 422 `{errors: {source_md: ["plan_errors"]}}` with the same body as the
     * check. A text that cannot be read at all (too long, not UTF-8...) is 422 with that code,
     * for a check and a save alike.
     */
    public function store(Request $request): JsonResponse
    {
        $body = Input::body($request);
        $text = $body['source_md'] ?? null;
        if (! is_string($text)) {
            // an empty text arrives as null: the request middleware turns empty strings into null
            Input::fail('source_md', $text === null ? 'required' : 'string');
        }
        $dryRun = $body['dry_run'] ?? false;
        if (! is_bool($dryRun)) {
            Input::fail('dry_run', 'boolean');
        }

        /** @var User $user */
        $user = $request->user();
        $answer = PlanImport::run($user, $text, $dryRun);

        if (in_array($answer['refused'], self::TEXT_REFUSALS, true)) {
            Input::fail('source_md', $answer['refused'], ['bytes' => $answer['bytes'], 'limits' => $answer['limits']]);
        }
        if ($dryRun) {
            return response()->json($answer);
        }
        if (! $answer['saved']) {
            Input::fail('source_md', 'plan_errors', $answer);
        }

        return response()->json($answer, $answer['replaces'] === null ? 201 : 200);
    }
}
