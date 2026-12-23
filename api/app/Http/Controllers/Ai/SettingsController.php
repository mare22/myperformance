<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\Runs\RunViews;
use App\Domain\Ai\Runs\TestRun;
use App\Domain\Ai\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Podešavanja -> AI. The secret is write-only: no answer of this API
 * (nor any other) carries it, only its last four characters.
 */
class SettingsController extends Controller
{
    /** GET /api/v1/ai/settings */
    public function show(Request $request): JsonResponse
    {
        return response()->json(Settings::payload($request->user()));
    }

    /** PUT /api/v1/ai/settings - {provider?, model?, effort?, monthly_budget_usd?} */
    public function update(Request $request): JsonResponse
    {
        Settings::update($request->user(), $request->all());

        return response()->json(Settings::payload($request->user()));
    }

    /** PUT /api/v1/ai/settings/secret - {secret} */
    public function secret(Request $request): JsonResponse
    {
        Settings::setSecret($request->user(), $request->input('secret'));

        return response()->json(Settings::payload($request->user()));
    }

    /** DELETE /api/v1/ai/settings/secret */
    public function forgetSecret(Request $request): JsonResponse
    {
        Settings::clearSecret($request->user());

        return response()->json(Settings::payload($request->user()));
    }

    /** POST /api/v1/ai/settings/test - 202 with the run to follow */
    public function test(Request $request): JsonResponse
    {
        return response()->json(['run' => RunViews::run(TestRun::start($request->user()))], 202);
    }
}
