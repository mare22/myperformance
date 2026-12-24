<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Muscles;
use App\Domain\Strength\Payloads\OverviewPayload;
use App\Domain\Strength\Rules;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The Strength page and the muscles pinned on it. */
class OverviewController extends Controller
{
    /** GET /api/v1/strength/overview */
    public function show(Request $request): JsonResponse
    {
        return response()->json(OverviewPayload::build(Context::for($request->user())));
    }

    /**
     * PUT /api/v1/strength/muscles/pins {muscles: [...]}: the muscles shown on the page, at most
     * Rules::MAX_PINS of Rules::MUSCLES, each once; the whole choice is replaced and an empty
     * list is a choice. Answers the page's `muscles` block as it now reads.
     */
    public function pins(Request $request): JsonResponse
    {
        $data = StrengthError::validate($request->all(), [
            'muscles' => ['present', 'array', 'list', 'max:'.Rules::MAX_PINS],
            'muscles.*' => ['string', 'distinct', Rule::in(Rules::MUSCLES)],
        ]);

        // the account's `updated_at` is the version other settings are edited against: a pin is not one of them
        $user = $request->user();
        User::withoutTimestamps(fn () => $user->forceFill(['strength_pins' => Muscles::ordered(array_values($data['muscles']))])->save());

        return response()->json(OverviewPayload::muscles(Context::for($user)));
    }
}
