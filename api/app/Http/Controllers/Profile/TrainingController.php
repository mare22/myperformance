<?php

namespace App\Http\Controllers\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Profile\Anchors;
use App\Domain\Profile\Rederive;
use App\Domain\Profile\TrainingSettings;
use App\Domain\Profile\Zones;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's anchors and zone sets (Settings -> Profile and zones). Never takes a user
 * id: every row is the caller's own, through the user scope. Thin: App\Domain\Profile does the
 * work. Every write answers the whole payload again, with `rederive` saying how many activities
 * were marked for a new derive and whether their derive was queued.
 */
class TrainingController extends Controller
{
    /** GET /api/v1/profile/training */
    public function show(Request $request): JsonResponse
    {
        return response()->json(TrainingSettings::show($this->ctx($request)));
    }

    /** PUT /api/v1/profile/anchors {field?: value|null..., updated_at?}: 200, 409 `stale` or 422. */
    public function anchors(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $marked = Anchors::put($ctx, Input::body($request), fn () => TrainingSettings::show($ctx));

        return $this->written($ctx, $marked);
    }

    /** PUT /api/v1/profile/zones/{kind} {mode: new|replace, zones: [...]}: 200 or 422. */
    public function zones(Request $request, string $kind): JsonResponse
    {
        $ctx = $this->ctx($request);

        return $this->written($ctx, Zones::put($ctx, $kind, Input::body($request)));
    }

    /** DELETE /api/v1/profile/zones/{kind}/{valid_from}: 200, 404 or 409 `last_set`. */
    public function deleteZones(Request $request, string $kind, string $validFrom): JsonResponse
    {
        $ctx = $this->ctx($request);

        return $this->written($ctx, Zones::delete($ctx, $kind, $validFrom));
    }

    private function written(Context $ctx, int $marked): JsonResponse
    {
        return response()->json(TrainingSettings::show($ctx) + ['rederive' => Rederive::queue($ctx->user, $marked)]);
    }

    private function ctx(Request $request): Context
    {
        return Context::for($request->user());
    }
}
