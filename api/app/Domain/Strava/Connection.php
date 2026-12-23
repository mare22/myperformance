<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Sources\Data\Grant;
use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSwitch;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Connecting and disconnecting a user's Strava (OAuth2 authorization code flow).
 *
 * - start(): a random state, kept (hashed) in the user's session with its time, and the
 *   authorize URL the browser goes to. Strava sends the browser back to the SPA route
 *   (config strava.redirect_path), which posts code, state and scope to complete().
 * - complete(): the state must be this session's, unused and younger than state_ttl_seconds; it
 *   is consumed either way. The granted scopes must include read and activity:read_all. The code
 *   is exchanged, the tokens stored encrypted on the user's Strava source_connections row and the first
 *   sync queued. A Strava athlete already linked to another account is refused with a generic
 *   code (strava_account_in_use) and the grant just made is revoked again.
 * - disconnect(): revoke at Strava (best effort), forget the tokens; the data stays.
 *
 * Every step refuses an unconfigured server.
 */
final class Connection
{
    public const SESSION_KEY = 'strava.oauth';

    public function __construct(private readonly TokenManager $tokens) {}

    public function start(User $user, Session $session, bool $replace = false): string
    {
        StravaConfig::require();
        // one source at a time: another live source is replaced only when the user said so
        $live = SourceConnection::forUser($user)->live()->first();
        if ($live !== null && $live->provider !== SourceProvider::Strava && ! $replace) {
            throw SourceSwitch::inUse($live->provider);
        }

        $state = Str::random(40);
        $session->put(self::SESSION_KEY, ['state' => hash('sha256', $state), 'user_id' => (int) $user->getKey(), 'at' => now()->getTimestamp(), 'replace' => $replace]);

        return rtrim((string) config('strava.oauth_base'), '/').'/authorize?'.http_build_query([
            'client_id' => StravaConfig::clientId(),
            'redirect_uri' => StravaConfig::redirectUri(),
            'response_type' => 'code',
            'approval_prompt' => 'auto',
            'scope' => implode(',', StravaConfig::scopes()),
            'state' => $state,
        ]);
    }

    public function complete(User $user, Session $session, string $code, string $state, string $scope): SourceConnection
    {
        StravaConfig::require();

        $pending = $session->pull(self::SESSION_KEY);
        $fresh = is_array($pending) && is_string($pending['state'] ?? null)
            && (int) ($pending['user_id'] ?? 0) === (int) $user->getKey()
            && now()->getTimestamp() - (int) ($pending['at'] ?? 0) <= (int) config('strava.state_ttl_seconds');
        if (! $fresh || ! hash_equals((string) $pending['state'], hash('sha256', $state))) {
            throw new StravaError('state_mismatch', 'This Strava authorization was not started here, or it expired; connect again.', 422);
        }

        $granted = array_filter(array_map('trim', explode(',', $scope)));
        $missing = array_values(array_diff(StravaConfig::scopes(), $granted));

        $tokens = $this->tokens->exchange($code);
        $athleteId = StravaId::of($tokens['athlete']);

        if ($missing !== []) {
            $this->revoke($tokens['access_token']);
            throw new StravaError('scope_missing', 'Strava was connected without access to all activities; connect again and keep every box ticked.', 422, ['missing' => $missing]);
        }

        // one Strava athlete, one account: an existence check only, never whose
        $taken = SourceConnection::acrossUsers()->strava()->where('external_account_id', (string) $athleteId)
            ->where('user_id', '!=', $user->getKey())->exists();
        if ($taken) {
            $this->refuseInUse($user, $tokens['access_token']);
        }

        // the one place a source is made live: replacing Garmin when the user said so
        $grant = new Grant((string) $athleteId, $tokens['refresh_token'], $tokens['access_token'], $tokens['expires_at']->toImmutable(), null, array_values($granted));
        try {
            [$account] = app(SourceSwitch::class)->connect($user, SourceProvider::Strava, $grant, (bool) ($pending['replace'] ?? false));
        } catch (SourceError $e) {
            if ($e->errorCode === 'account_in_use') {
                // two completes for one athlete at the same moment: the other one won
                $this->refuseInUse($user, $tokens['access_token']);
            }
            $this->revoke($tokens['access_token']); // another source was connected meanwhile
            throw $e;
        }

        StravaSyncJob::dispatch((int) $user->getKey(), 'connect');

        return $account;
    }

    /** @return bool whether Strava confirmed the revocation */
    public function disconnect(User $user): bool
    {
        $account = $user->stravaConnection()->first();
        if ($account === null || $account->credential === null) {
            throw StravaError::notConnected();
        }
        $revoked = StravaConfig::configured() ? $this->tokens->deauthorize($account) : false;
        $this->forget($account, null);

        return $revoked;
    }

    /** Drop the tokens of an account (a disconnect, or a deauthorization Strava confirmed). */
    public function forget(SourceConnection $account, ?string $error): void
    {
        $account->forceFill([
            'access_token' => null,
            'credential' => null,
            'expires_at' => null,
            'disconnected_at' => now(),
            'last_error' => $error,
            'last_error_at' => $error === null ? null : now(),
        ])->save();
    }

    /** @throws StravaError strava_account_in_use, after revoking the grant just made */
    private function refuseInUse(User $user, string $accessToken): never
    {
        $this->revoke($accessToken);
        Log::warning('Strava connect refused: athlete linked to another account', ['user_id' => $user->getKey()]);
        throw new StravaError('strava_account_in_use', 'This Strava account cannot be connected here.', 409);
    }

    private function revoke(string $accessToken): void
    {
        $account = new SourceConnection;
        $account->forceFill(['access_token' => $accessToken, 'expires_at' => now()->addHour()]);
        try {
            $this->tokens->deauthorize($account);
        } catch (StravaError) {
            // best effort: the grant also dies with the code that is never used again
        }
    }
}
