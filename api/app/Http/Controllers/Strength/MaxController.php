<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\Payloads\MaxCards;
use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\StrengthMax;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The max cards and tested maxes. {max} is the id or the client_id. */
class MaxController extends Controller
{
    /** GET /api/v1/strength/maxes */
    public function index(Request $request): JsonResponse
    {
        return response()->json(MaxesPayload::build(Context::for($request->user())));
    }

    /** POST /api/v1/strength/maxes - a tested max (201 new, 200 when its client_id exists) */
    public function store(Request $request): JsonResponse
    {
        [$max, $created] = (new LibraryWriter($request->user()))->createMax($request->all());

        return response()->json(self::answer($request, $max), $created ? 201 : 200);
    }

    /** PATCH /api/v1/strength/maxes/{max} */
    public function update(Request $request, string $max): JsonResponse
    {
        $row = (new LibraryWriter($request->user()))->updateMax(Lookup::find(StrengthMax::class, $max), $request->all());

        return response()->json(self::answer($request, $row));
    }

    /** DELETE /api/v1/strength/maxes/{max} */
    public function destroy(Request $request, string $max): JsonResponse
    {
        (new LibraryWriter($request->user()))->deleteMax(Lookup::find(StrengthMax::class, $max));

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> the max and its movement's card as it is now */
    private static function answer(Request $request, StrengthMax $max): array
    {
        $ctx = Context::for($request->user());
        $index = ExerciseIndex::load($ctx->today);
        $movement = $index->forBook((int) $max->user_exercise_id);

        return [
            'max' => LibraryWriter::maxShape($max),
            'card' => $movement === null ? null : (new MaxCards($ctx, $index))->card($movement['ref']),
        ];
    }
}
