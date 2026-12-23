<?php

namespace App\Http\Controllers\Sources;

use App\Domain\Garmin\GarminConfig;
use App\Domain\Garmin\GarminError;
use App\Domain\Garmin\GarminProvider;
use App\Domain\Sources\SourceStatus;
use App\Domain\Strava\TokenManager;
use App\Http\Controllers\Controller;
use App\Jobs\Sources\SourceSyncJob;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's activity source: the overview of both
 * providers, and Garmin's own actions. Strava's actions stay at /api/v1/strava (its OAuth callback
 * and open tabs use them; a switch to Strava passes `replace` there). Never takes a user id; the
 * key is read once, never echoed, never logged.
 */
class SourcesController extends Controller
{
    /** GET /api/v1/sources */
    public function show(Request $request): JsonResponse
    {
        return response()->json(SourceStatus::for($this->user($request)));
    }

    /**
     * POST /api/v1/sources/garmin {api_key, key_valid_days, replace?}: check the key with Garmin
     * and connect it; with replace, Strava is disconnected (and deauthorized) in the same step.
     */
    public function connectGarmin(Request $request, GarminProvider $garmin, TokenManager $tokens): JsonResponse
    {
        $user = $this->user($request);
        GarminConfig::require();
        $data = $request->validate([
            'api_key' => ['required', 'string', 'max:4096'],
            'key_valid_days' => ['required', 'integer', Rule::in(GarminConfig::keyValidDays())],
            'replace' => ['sometimes', 'boolean'],
        ]);
        [, $previous] = $garmin->connect($user, $data['api_key'], (int) $data['key_valid_days'], (bool) ($data['replace'] ?? false));
        $revoked = null;
        if ($previous?->provider === SourceProvider::Strava) {
            $revoked = $tokens->deauthorize($previous); // best effort: the tokens are already forgotten here
        }

        return response()->json([...SourceStatus::for($user->refresh()), 'revoked_at_strava' => $revoked], 201);
    }

    /** PUT /api/v1/sources/garmin/key {api_key, key_valid_days}: a new key for the same Garmin account. */
    public function replaceGarminKey(Request $request, GarminProvider $garmin): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'api_key' => ['required', 'string', 'max:4096'],
            'key_valid_days' => ['required', 'integer', Rule::in(GarminConfig::keyValidDays())],
        ]);
        $garmin->replaceKey($user, $data['api_key'], (int) $data['key_valid_days']);

        return response()->json(SourceStatus::for($user));
    }

    /** POST /api/v1/sources/garmin/sync: queue a run now (202). */
    public function syncGarmin(Request $request): JsonResponse
    {
        $user = $this->user($request);
        GarminConfig::require();
        $connection = SourceConnection::query()->garmin()->live()->first(); // the signed-in user's, through the user scope
        if ($connection === null) {
            throw GarminError::notConnected();
        }
        SourceSyncJob::dispatch((int) $user->getKey(), SourceProvider::Garmin->value, 'manual');

        return response()->json(['queued' => true], 202);
    }

    /** DELETE /api/v1/sources/garmin: forget the key and the token; the activities stay. */
    public function disconnectGarmin(Request $request, GarminProvider $garmin): JsonResponse
    {
        $user = $this->user($request);
        $garmin->disconnect($user);

        return response()->json(SourceStatus::for($user));
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
