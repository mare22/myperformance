<?php

namespace App\Http\Controllers\Strength;

use App\Domain\Strength\SessionWriter;
use App\Http\Controllers\Controller;
use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One exercise (line) of a session and its sets. {exercise} and {set} are
 * the server id or the client_id; another user's is a 404. Every answer is the whole session.
 */
class SessionExerciseController extends Controller
{
    /** PATCH /api/v1/strength/session-exercises/{exercise} */
    public function update(Request $request, string $exercise): JsonResponse
    {
        $line = (new SessionWriter($request->user()))->updateExercise(Lookup::find(StrengthSessionExercise::class, $exercise), $request->all());

        return SessionController::answer($request, $line->session()->firstOrFail(), 200,
            ['type' => 'exercise', 'id' => (int) $line->getKey(), 'client_id' => $line->client_id, 'version' => (int) $line->version, 'created' => false]);
    }

    /** DELETE /api/v1/strength/session-exercises/{exercise} */
    public function destroy(Request $request, string $exercise): JsonResponse
    {
        $line = Lookup::find(StrengthSessionExercise::class, $exercise);
        $session = (new SessionWriter($request->user()))->deleteExercise($line);

        return SessionController::answer($request, $session, 200, ['type' => 'exercise', 'id' => (int) $line->getKey(), 'deleted' => true, 'created' => false]);
    }

    /** POST /api/v1/strength/session-exercises/{exercise}/sets - add a set */
    public function storeSet(Request $request, string $exercise): JsonResponse
    {
        [$set, $created] = (new SessionWriter($request->user()))->addSet(Lookup::find(StrengthSessionExercise::class, $exercise), $request->all());

        return SessionController::answer($request, $set->session()->firstOrFail(), $created ? 201 : 200,
            ['type' => 'set', 'id' => (int) $set->getKey(), 'client_id' => $set->client_id, 'version' => (int) $set->version, 'created' => $created]);
    }

    /** POST /api/v1/strength/session-exercises/{exercise}/order - {sets: [ids or client ids]} */
    public function order(Request $request, string $exercise): JsonResponse
    {
        $line = Lookup::find(StrengthSessionExercise::class, $exercise);
        $session = (new SessionWriter($request->user()))->reorderSets($line, $request->all());

        return SessionController::answer($request, $session, 200, ['type' => 'exercise', 'id' => (int) $line->getKey(), 'created' => false]);
    }

    /** PATCH /api/v1/strength/sets/{set} */
    public function updateSet(Request $request, string $set): JsonResponse
    {
        $row = (new SessionWriter($request->user()))->updateSet(Lookup::find(StrengthSet::class, $set), $request->all());

        return SessionController::answer($request, $row->session()->firstOrFail(), 200,
            ['type' => 'set', 'id' => (int) $row->getKey(), 'client_id' => $row->client_id, 'version' => (int) $row->version, 'created' => false]);
    }

    /** DELETE /api/v1/strength/sets/{set} */
    public function destroySet(Request $request, string $set): JsonResponse
    {
        $row = Lookup::find(StrengthSet::class, $set);
        $session = (new SessionWriter($request->user()))->deleteSet($row);

        return SessionController::answer($request, $session, 200, ['type' => 'set', 'id' => (int) $row->getKey(), 'deleted' => true, 'created' => false]);
    }
}
