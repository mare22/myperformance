<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Strava's OAuth2: the code exchange at connect, the access token (six hours) and its refresh,
 * and deauthorization at disconnect.
 *
 * **A refresh token is used once.** Strava rotates it on every exchange, so two workers that
 * refresh with the same stored token at the same time would leave one of them holding a token
 * Strava has already replaced. A refresh therefore runs inside a transaction that holds the
 * account's row lock (SELECT ... FOR UPDATE) across the call: a second worker waits on the lock,
 * then re-reads the row and finds a fresh access token (or, when forced, a refresh token that is
 * no longer the one it started from), and uses that instead of exchanging again. The new access
 * token, refresh token and expiry are written in one UPDATE before the lock is released.
 *
 * Tokens are encrypted at rest (SourceConnection casts) and never logged or returned.
 */
final class TokenManager
{
    /** A token that is valid for at least the refresh skew, refreshing it first if needed. */
    public function accessToken(SourceConnection $account): string
    {
        if ($account->access_token !== null && $account->expires_at !== null
            && $account->expires_at->getTimestamp() > now()->getTimestamp() + (int) config('strava.refresh_skew_seconds')) {
            return (string) $account->access_token;
        }

        return (string) $this->refresh($account)->access_token;
    }

    /**
     * Rotate the tokens under the row lock. Without $force a token another worker refreshed
     * meanwhile is taken as it is; with $force (Strava said 401) a rotation another worker did
     * since $account was read counts as the refresh.
     *
     * @throws StravaError token_invalid (Strava refused the refresh token), not_connected
     */
    public function refresh(SourceConnection $account, bool $force = false): SourceConnection
    {
        $seenRefresh = $account->credential;

        try {
            $fresh = $this->rotate($account, $force, $seenRefresh);
        } catch (StravaError $e) {
            if ($e->errorCode === 'token_invalid') {
                // recorded after the rollback, so the screen can say "connect again"
                UserScope::actingAs((int) $account->user_id, fn () => SourceConnection::query()->whereKey($account->getKey())
                    ->update(['last_error' => 'token_invalid', 'last_error_at' => now()]));
                Log::warning('Strava refused a refresh token', ['user_id' => $account->user_id]);
            }
            throw $e;
        }

        $account->setRawAttributes($fresh->getAttributes(), true);

        return $account;
    }

    private function rotate(SourceConnection $account, bool $force, ?string $seenRefresh): SourceConnection
    {
        return UserScope::actingAs((int) $account->user_id, fn () => DB::transaction(function () use ($account, $force, $seenRefresh): SourceConnection {
            /** @var SourceConnection|null $row */
            $row = SourceConnection::query()->whereKey($account->getKey())->lockForUpdate()->first();
            if ($row === null || $row->credential === null) {
                throw StravaError::notConnected();
            }
            $skew = (int) config('strava.refresh_skew_seconds');
            $stillFresh = $row->access_token !== null && $row->expires_at !== null && $row->expires_at->getTimestamp() > now()->getTimestamp() + $skew;
            if ((! $force && $stillFresh) || ($force && $row->credential !== $seenRefresh)) {
                return $row; // another worker rotated it while this one waited
            }

            $response = $this->post('/token', [
                'client_id' => StravaConfig::clientId(),
                'client_secret' => StravaConfig::clientSecret(),
                'grant_type' => 'refresh_token',
                'refresh_token' => $row->credential,
            ]);
            if (in_array($response->status(), [400, 401, 403], true)) {
                throw StravaError::tokenInvalid();
            }
            $tokens = $this->tokens($response);
            $row->forceFill([
                'access_token' => $tokens['access_token'],
                'credential' => $tokens['refresh_token'],
                'expires_at' => $tokens['expires_at'],
                'token_refreshed_at' => now(),
            ])->save();

            return $row;
        }));
    }

    /**
     * The authorization code from the callback, exchanged for tokens and the athlete summary.
     *
     * @return array{access_token: string, refresh_token: string, expires_at: Carbon, athlete: array<string, mixed>}
     */
    public function exchange(string $code): array
    {
        $response = $this->post('/token', [
            'client_id' => StravaConfig::clientId(),
            'client_secret' => StravaConfig::clientSecret(),
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]);
        if ($response->clientError()) {
            throw new StravaError('code_rejected', 'Strava did not accept this authorization; connect again.', 422);
        }
        $tokens = $this->tokens($response);
        $athlete = $response->json('athlete');
        if (StravaId::of($athlete) === null) {
            throw new StravaError('strava_error', 'Strava answered the authorization without an athlete.', 502);
        }

        return $tokens + ['athlete' => $athlete];
    }

    /**
     * Revoke the application's access at Strava. Returns whether Strava confirmed it; the
     * caller forgets the tokens either way.
     */
    public function deauthorize(SourceConnection $account): bool
    {
        try {
            $token = $this->accessToken($account);
            $response = $this->post('/deauthorize', ['access_token' => $token]);
        } catch (StravaError) {
            return false; // the token is already dead: nothing left to revoke
        }

        return $response->successful() || in_array($response->status(), [401], true);
    }

    /** POST to Strava's OAuth endpoint; a network failure is a 502 StravaError, never a 500. */
    private function post(string $path, array $form): Response
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('strava.timeout_seconds'))
                ->post(rtrim((string) config('strava.oauth_base'), '/').$path, $form);
        } catch (ConnectionException) {
            throw new StravaError('strava_unreachable', 'Strava could not be reached; try again later.', 502);
        }
        if ($response->status() === 429) {
            throw Budget::exhausted($response->headers());
        }
        if ($response->serverError()) {
            throw new StravaError('strava_unavailable', 'Strava is not answering properly; try again later.', 502);
        }

        return $response;
    }

    /** @return array{access_token: string, refresh_token: string, expires_at: Carbon} */
    private function tokens(Response $response): array
    {
        $access = $response->json('access_token');
        $refresh = $response->json('refresh_token');
        $expires = $response->json('expires_at');
        if (! $response->successful() || ! is_string($access) || ! is_string($refresh) || ! is_numeric($expires)) {
            throw new StravaError('strava_error', 'Strava answered the token request with something unexpected.', 502);
        }

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_at' => now()->setTimestamp((int) $expires)];
    }
}
