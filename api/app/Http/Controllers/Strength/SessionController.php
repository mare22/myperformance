<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\Payloads\SessionListPayload;
use App\Domain\Strength\Payloads\SessionPayload;
use App\Domain\Strength\SessionWriter;
use App\Domain\Training\Payloads\Context;
use App\Http\Controllers\Controller;
use App\Models\StrengthSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gym sessions: the list, one session, and the session-level writes of
 * the manual logger. {session} is the server id or the client_id; another user's is a 404.
 */
class SessionController extends Controller
{
    /** GET /api/v1/strength/sessions */
    public function index(Request $request): JsonResponse
    {
        return response()->json(SessionListPayload::build(Context::for($request->user()), $request->query()));
    }

    /** GET /api/v1/strength/sessions/{session} */
    public function show(Request $request, string $session): JsonResponse
    {
        return response()->json(SessionPayload::build(Context::for($request->user()), Lookup::find(StrengthSession::class, $session)));
    }

    /** POST /api/v1/strength/sessions - 201 new, 200 when its client_id exists already */
    public function store(Request $request): JsonResponse
    {
        [$session, $created] = (new SessionWriter($request->user()))->createSession($request->all());

        return self::answer($request, $session, $created ? 201 : 200, ['type' => 'session', 'id' => (int) $session->getKey(), 'created' => $created]);
    }

    /** PATCH /api/v1/strength/sessions/{session} */
    public function update(Request $request, string $session): JsonResponse
    {
        $row = (new SessionWriter($request->user()))->updateSession(Lookup::find(StrengthSession::class, $session), $request->all());

        return self::answer($request, $row, 200, ['type' => 'session', 'id' => (int) $row->getKey(), 'created' => false]);
    }

    /** DELETE /api/v1/strength/sessions/{session} */
    public function destroy(Request $request, string $session): JsonResponse
    {
        (new SessionWriter($request->user()))->deleteSession(Lookup::find(StrengthSession::class, $session));

        return response()->json(null, 204);
    }

    /** POST /api/v1/strength/sessions/{session}/exercises - add an exercise (with its sets) */
    public function storeExercise(Request $request, string $session): JsonResponse
    {
        [$line, $created] = (new SessionWriter($request->user()))->addExercise(Lookup::find(StrengthSession::class, $session), $request->all());

        return self::answer($request, $line->session()->firstOrFail(), $created ? 201 : 200,
            ['type' => 'exercise', 'id' => (int) $line->getKey(), 'client_id' => $line->client_id, 'version' => (int) $line->version, 'created' => $created]);
    }

    /** POST /api/v1/strength/sessions/{session}/order - {exercises: [ids or client ids]} */
    public function order(Request $request, string $session): JsonResponse
    {
        $row = (new SessionWriter($request->user()))->reorderExercises(Lookup::find(StrengthSession::class, $session), $request->all());

        return self::answer($request, $row, 200, ['type' => 'session', 'id' => (int) $row->getKey(), 'created' => false]);
    }

    /**
     * The session as GET shows it, with what was written.
     *
     * @param  array<string, mixed>  $written
     */
    public static function answer(Request $request, StrengthSession $session, int $status, array $written): JsonResponse
    {
        $payload = SessionPayload::build(Context::for($request->user()), $session->refresh());

        return response()->json($payload + ['written' => $written], $status);
    }
}
