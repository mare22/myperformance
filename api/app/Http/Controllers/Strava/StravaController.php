<?php

namespace App\Http\Controllers\Strava;

use App\Domain\Strava\Connection;
use App\Domain\Strava\StravaConfig;
use App\Domain\Strava\StravaError;
use App\Domain\Strava\StravaStatus;
use App\Http\Controllers\Controller;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's own Strava link. Never takes a user id: every action is
 * the caller's.
 */
class StravaController extends Controller
{
    /** GET /api/v1/strava */
    public function show(Request $request): JsonResponse
    {
        return response()->json(StravaStatus::for($this->user($request)));
    }

    /**
     * POST /api/v1/strava/connect {replace?} -> {authorize_url}: the browser goes there next. With
     * Garmin connected, `replace: true` (the user confirmed a switch) or 409 source_in_use.
     */
    public function connect(Request $request, Connection $connection): JsonResponse
    {
        $user = $this->user($request);
        StravaConfig::require();
        $url = $connection->start($user, $this->session($request), $request->boolean('replace'));

        return response()->json(['authorize_url' => $url]);
    }

    /**
     * POST /api/v1/strava/connect/complete {code, state, scope} (or {error, state} when the user
     * said no at Strava): what the SPA's callback route received in its query string.
     */
    public function complete(Request $request, Connection $connection): JsonResponse
    {
        $user = $this->user($request);
        StravaConfig::require();
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:255'],
            'state' => ['required', 'string', 'max:255'],
            'scope' => ['nullable', 'string', 'max:255'],
            'error' => ['nullable', 'string', 'max:64'],
        ]);
        if (($data['error'] ?? null) !== null || ($data['code'] ?? null) === null) {
            $this->session($request)->forget(Connection::SESSION_KEY);
            throw new StravaError('access_denied', 'Strava was not connected.', 422);
        }

        $connection->complete($user, $this->session($request), $data['code'], $data['state'], (string) ($data['scope'] ?? ''));

        return response()->json(StravaStatus::for($user->refresh()), 201);
    }

    /** POST /api/v1/strava/sync: queue a run now (202). */
    public function sync(Request $request): JsonResponse
    {
        $user = $this->user($request);
        StravaConfig::require();
        $account = $user->stravaConnection()->first();
        if ($account === null || $account->credential === null || $account->disconnected_at !== null) {
            throw StravaError::notConnected();
        }
        StravaSyncJob::dispatch((int) $user->getKey(), 'manual');

        return response()->json(['queued' => true], 202);
    }

    /** DELETE /api/v1/strava: revoke at Strava and forget the tokens; the data stays. */
    public function disconnect(Request $request, Connection $connection): JsonResponse
    {
        $user = $this->user($request);
        $revoked = $connection->disconnect($user);

        return response()->json([...StravaStatus::for($user), 'revoked_at_strava' => $revoked]);
    }

    /** The OAuth state lives in the browser's session: a request without one (a bearer token) cannot connect. */
    private function session(Request $request): Session
    {
        if (! $request->hasSession()) {
            throw new StravaError('session_required', 'Connect Strava from the app in the browser.', 400);
        }

        return $request->session();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
