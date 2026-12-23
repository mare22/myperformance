<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * Garmin's Personal API tokens. The user's key is exchanged
 * for a JWT (plain text; its `exp` claim says when it ends, 24 h; `garmin_guid` names the account).
 * There is no refresh token: a new exchange uses the key again, and Garmin limits how often.
 *
 * - The token is reused while more than `token_refresh_window_seconds` is left (Garmin's own
 *   client does the same), kept encrypted on the connection.
 * - At most one exchange per connection in `token_min_interval_seconds`, and
 *   `app_exchanges_per_hour` for the whole app; past either the run pauses (`rate_limited`).
 * - Under the connection's row lock, so two workers never exchange at once.
 * - A key Garmin refuses is `key_invalid`: written on the connection, and no request is made with
 *   it again until the user pastes a new one. Garmin saying "too many" pauses the connection,
 *   longer each time in a row (`pause_backoff_seconds`); nothing sleeps.
 */
final class GarminTokens
{
    public const EXCHANGES_KEY = 'garmin:token-exchanges';

    /** A token that lives at least the refresh window more, exchanging the key first when needed. */
    public function accessToken(SourceConnection $connection): string
    {
        if (self::fresh($connection)) {
            return (string) $connection->access_token;
        }

        return (string) $this->exchange($connection)->access_token;
    }

    /**
     * Exchange the key under the row lock. Without $force a token another worker got meanwhile is
     * taken as it is; $force (Garmin refused the token) exchanges unless one was just made.
     *
     * @throws GarminError key_invalid, not_connected, rate_limited (paused), garmin_unavailable
     */
    public function exchange(SourceConnection $connection, bool $force = false): SourceConnection
    {
        $seen = $connection->token_refreshed_at?->getTimestamp();
        try {
            $fresh = UserScope::actingAs((int) $connection->user_id, fn () => DB::transaction(function () use ($connection, $force, $seen): SourceConnection {
                /** @var SourceConnection|null $row */
                $row = SourceConnection::query()->whereKey($connection->getKey())->lockForUpdate()->first();
                if ($row === null || ! $row->isLive()) {
                    throw GarminError::notConnected();
                }
                if ($row->last_error === 'key_invalid') {
                    throw GarminError::keyInvalid();
                }
                if ($row->paused_until !== null && $row->paused_until->isFuture()) {
                    throw GarminError::paused(CarbonImmutable::parse($row->paused_until));
                }
                if ((! $force && self::fresh($row)) || ($force && $row->token_refreshed_at?->getTimestamp() !== $seen)) {
                    return $row; // another worker exchanged while this one waited
                }
                $interval = (int) config('garmin.token_min_interval_seconds');
                if ($row->token_refreshed_at !== null && $row->token_refreshed_at->getTimestamp() > now()->getTimestamp() - $interval) {
                    throw GarminError::paused(CarbonImmutable::parse($row->token_refreshed_at)->addSeconds($interval), 'A Garmin token was made less than an hour ago.');
                }
                if (RateLimiter::tooManyAttempts(self::EXCHANGES_KEY, (int) config('garmin.app_exchanges_per_hour'))) {
                    throw GarminError::paused(now()->toImmutable()->addSeconds(RateLimiter::availableIn(self::EXCHANGES_KEY)), 'The app made its share of Garmin tokens this hour.');
                }
                RateLimiter::hit(self::EXCHANGES_KEY, 3600);

                $token = self::request((string) $row->credential);
                $row->forceFill([
                    'access_token' => $token['access_token'],
                    'expires_at' => $token['expires_at'],
                    'token_refreshed_at' => now(),
                    'failures' => 0,
                    'paused_until' => null,
                ])->save();

                return $row;
            }));
        } catch (GarminError $e) {
            self::record($connection, $e);
            throw $e;
        }
        $connection->setRawAttributes($fresh->getAttributes(), true);

        return $connection;
    }

    /**
     * One exchange of a key, nothing saved: the connect form checks a key with it before anything
     * is stored. Returns the token, when it ends and the Garmin account it belongs to.
     *
     * @return array{access_token: string, expires_at: CarbonImmutable, account_id: ?string}
     *
     * @throws GarminError key_invalid, rate_limited, garmin_unavailable, garmin_error
     */
    public static function request(#[SensitiveParameter] string $key): array
    {
        $key = trim($key);
        if ($key === '') {
            throw GarminError::keyInvalid();
        }
        try {
            $response = Http::withHeaders(['Accept' => '*/*', 'Authorization' => 'ApiKey '.$key])
                ->timeout(GarminConfig::timeout())->withBody('', 'text/plain')->post(GarminConfig::tokenUrl());
        } catch (ConnectionException) {
            throw GarminError::unavailable();
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw GarminError::keyInvalid();
        }
        $retry = $response->json('retryInSeconds');
        if ($response->status() === 429 || is_numeric($retry)) {
            throw self::blocked(is_numeric($retry) ? (int) $retry : null);
        }
        if ($response->serverError()) {
            throw GarminError::unavailable();
        }
        $jwt = trim($response->body());
        $claims = $response->successful() ? self::claims($jwt) : null;
        if ($claims === null || ! is_numeric($claims['exp'] ?? null)) {
            throw GarminError::unexpected();
        }

        return [
            'access_token' => $jwt,
            'expires_at' => CarbonImmutable::createFromTimestampUTC((int) $claims['exp']),
            'account_id' => is_string($claims['garmin_guid'] ?? null) && $claims['garmin_guid'] !== '' ? $claims['garmin_guid'] : null,
        ];
    }

    /** Garmin said stop: a pause of at least the back-off (the connection's record() lengthens it). */
    public static function blocked(?int $retryInSeconds): GarminError
    {
        $seconds = $retryInSeconds !== null && $retryInSeconds > 0 ? $retryInSeconds : (int) (config('garmin.pause_backoff_seconds')[0] ?? 3600);

        return new GarminError('rate_limited', 'Garmin asked to wait before the next request.', 429,
            ['window' => 'paused', 'resumes_at' => now()->toImmutable()->addSeconds($seconds)->toIso8601String(), 'retry_in' => $retryInSeconds]);
    }

    /**
     * What a refusal leaves on the connection, after the transaction: a refused key stops every
     * further exchange; Garmin's stop pauses it, longer each time in a row.
     */
    public static function record(SourceConnection $connection, GarminError $e): void
    {
        $changes = null;
        if ($e->errorCode === 'key_invalid') {
            $changes = ['last_error' => 'key_invalid', 'last_error_at' => now()];
        } elseif ($e->errorCode === 'rate_limited' && array_key_exists('retry_in', $e->extra)) {
            $backoff = array_values((array) config('garmin.pause_backoff_seconds'));
            $failures = (int) $connection->failures;
            $wait = max((int) ($backoff[min($failures, count($backoff) - 1)] ?? 3600), (int) ($e->extra['retry_in'] ?? 0));
            $changes = ['paused_until' => now()->addSeconds($wait), 'failures' => $failures + 1,
                'last_error' => 'garmin_paused', 'last_error_at' => now()];
            Log::warning('Garmin paused a connection', ['user_id' => $connection->user_id, 'seconds' => $wait]);
        }
        if ($changes !== null) {
            UserScope::actingAs((int) $connection->user_id, fn () => SourceConnection::query()->whereKey($connection->getKey())->update($changes));
            $connection->forceFill($changes);
        }
    }

    private static function fresh(SourceConnection $connection): bool
    {
        return $connection->access_token !== null && $connection->expires_at !== null
            && $connection->expires_at->getTimestamp() > now()->getTimestamp() + (int) config('garmin.token_refresh_window_seconds');
    }

    /** @return array<string, mixed>|null the JWT's claims, unverified (Garmin checks the token, not us) */
    private static function claims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/').str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);
        $claims = $json === false ? null : json_decode($json, true);

        return is_array($claims) ? $claims : null;
    }
}
