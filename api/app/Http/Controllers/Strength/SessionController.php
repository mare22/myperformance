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

/**
 * A gym activity's session, written as a sentence: the create, and the two edits of a session
 * (its sentence while it waits to be processed, the activity it is tied to). {session} is the
 * server id or the client_id; another user's is a 404. Every answer is the whole session.
 */
class SessionController extends Controller
{
    /**
     * POST /api/v1/strength/sessions {activity_id, sentence, client_id?}: the sentence is stored
     * verbatim and waits to be processed. 201 new, 200 when its client_id exists already.
     */
    public function store(Request $request): JsonResponse
    {
        $input = StrengthError::validate($request->all(), [
            'client_id' => ['nullable', 'uuid'],
            'activity_id' => ['required', 'integer', 'min:1'],
            'sentence' => ['required', 'string', 'max:'.Rules::SENTENCE_MAX],
        ]);
        [$session, $created] = (new SessionWriter($request->user()))->createSession($input);

        return self::answer($request, $session, $created ? 201 : 200, $created);
    }

    /** PATCH /api/v1/strength/sessions/{session} {sentence?, activity_id?, version?} */
    public function update(Request $request, string $session): JsonResponse
    {
        $row = (new SessionWriter($request->user()))->updateSession(Lookup::find(StrengthSession::class, $session), $request->all());

        return self::answer($request, $row, 200, false);
    }

    /** The session as its activity's block shows it, with what was written. */
    private static function answer(Request $request, StrengthSession $session, int $status, bool $created): JsonResponse
    {
        $payload = SessionPayload::build(Context::for($request->user()), $session->refresh());

        return response()->json($payload + ['written' => ['type' => 'session', 'id' => (int) $session->getKey(), 'created' => $created]], $status);
    }
}
