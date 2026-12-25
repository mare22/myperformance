<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\SessionPayload;
use App\Domain\Strength\Rules;
use App\Domain\Strength\SessionWriter;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\StrengthSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * A gym activity's session: the create (a sentence, or exercises with their sets), the edits (the
 * sentence while it waits to be processed, the activity it is tied to, all its exercises at once)
 * and the delete. {session} is the server id or the client_id; another user's is a 404. Every
 * answer but the delete's is the whole session with its cards.
 */
class SessionController extends Controller
{
    /**
     * POST /api/v1/strength/sessions {activity_id, client_id?} and one of the two: `sentence`,
     * stored verbatim, waits to be processed; `exercises`, shaped as in replace(), are the session
     * and its sentence is composed from them. 201 new, 200 when its client_id exists already.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', StrengthSession::class);
        $input = StrengthError::validate($request->all(), [
            'client_id' => ['nullable', 'uuid'],
            'activity_id' => ['required', 'integer', 'min:1'],
            'sentence' => ['nullable', 'required_without:exercises', 'string', 'max:'.Rules::SENTENCE_MAX],
        ]);
        if ($request->input('exercises') !== null) {
            $input['exercises'] = SessionWriter::exerciseItems($request->all());
        }
        [$session, $created] = (new SessionWriter($request->user()))->createSession($input);

        return self::answer($request, $session, $created ? 201 : 200, $created);
    }

    /** PATCH /api/v1/strength/sessions/{session} {sentence?, activity_id?, version?} */
    public function update(Request $request, string $session): JsonResponse
    {
        $row = self::find($session, 'update');

        return self::answer($request, (new SessionWriter($request->user()))->updateSession($row, $request->all()), 200, false);
    }

    /**
     * PUT /api/v1/strength/sessions/{session}/exercises {version, exercises: [{line_ids?,
     * user_exercise_id | exercise | name, count, per_side, sets: [{reps, weight_kg, seconds,
     * distance_m, kind?, rpe?}]}]}: all of the session's exercises, in order.
     */
    public function replace(Request $request, string $session): JsonResponse
    {
        $row = self::find($session, 'update');

        return self::answer($request, (new SessionWriter($request->user()))->replaceExercises($row, $request->all()), 200, false);
    }

    /** DELETE /api/v1/strength/sessions/{session} {version?} */
    public function destroy(Request $request, string $session): Response
    {
        $row = self::find($session, 'delete');
        (new SessionWriter($request->user()))->deleteSession($row, $request->all());

        return response()->noContent();
    }

    private static function find(string $ref, string $ability): StrengthSession
    {
        $session = Lookup::find(StrengthSession::class, $ref);
        Gate::authorize($ability, $session);

        return $session;
    }

    /** The session as its activity's block shows it, with what was written. */
    private static function answer(Request $request, StrengthSession $session, int $status, bool $created): JsonResponse
    {
        $payload = SessionPayload::withCards(Context::for($request->user()), $session->refresh());

        return response()->json($payload + ['written' => ['type' => 'session', 'id' => (int) $session->getKey(), 'created' => $created]], $status);
    }
}
