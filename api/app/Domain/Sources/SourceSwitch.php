<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Sources\Data\Grant;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Connecting a source and switching between them, the database part.
 * One source per user: the database refuses a second live connection
 * (source_connections_one_live), and this is the one place that makes one live.
 *
 * - connect(): after the provider handshake (nothing saved yet), in one transaction: the user's
 *   connection rows locked; another live source refused (409 source_in_use) unless `$replace`,
 *   which disconnects it in the same transaction; the anchor (`import_from`, the newest activity
 *   either source brought in, deleted ones too) set; the provider's row made live. Returns the connection and the
 *   old one's last state, so the caller can revoke it at its provider after the commit.
 * - disconnect(): credential and token forgotten, the data stays.
 */
final class SourceSwitch
{
    /**
     * @return array{0: SourceConnection, 1: ?SourceConnection} the live connection, and what was disconnected (with its tokens) or null
     *
     * @throws SourceError source_in_use (another source is live and no replace), account_in_use (another user holds the provider account)
     */
    public function connect(User $user, SourceProvider $provider, Grant $grant, bool $replace): array
    {
        try {
            return DB::transaction(function () use ($user, $provider, $grant, $replace): array {
                $rows = SourceConnection::forUser($user)->lockForUpdate()->get();
                $other = $rows->first(fn (SourceConnection $c) => $c->provider !== $provider && $c->isLive());
                if ($other !== null && ! $replace) {
                    throw self::inUse($other->provider);
                }
                $previous = null;
                if ($other !== null) {
                    $previous = clone $other;
                    $this->forget($other, null);
                }

                // deleted sessions count too: the new source must not bring back one the user deleted
                $anchor = Activity::withTrashed()->forUser($user)->whereIn('source', [SourceProvider::Strava->value, SourceProvider::Garmin->value])->max('start_utc');
                $row = $rows->first(fn (SourceConnection $c) => $c->provider === $provider) ?? new SourceConnection;
                $row->forceFill(['user_id' => $user->getKey()])->fill([
                    'provider' => $provider->value,
                    'external_account_id' => $grant->externalAccountId,
                    'access_token' => $grant->accessToken,
                    'credential' => $grant->credential,
                    'expires_at' => $grant->expiresAt,
                    'credential_expires_at' => $grant->credentialExpiresAt,
                    'scopes' => $grant->scopes,
                    'connected_at' => now(),
                    'disconnected_at' => null,
                    'last_error' => null,
                    'last_error_at' => null,
                    'token_refreshed_at' => now(),
                    'import_from' => $anchor,
                    'paused_until' => null,
                    'failures' => 0,
                ]);
                $row->save();

                return [$row, $previous];
            });
        } catch (UniqueConstraintViolationException $e) {
            // two connects at the same moment (one live per user), or another user's provider account
            throw str_contains($e->getMessage(), 'source_connections_one_live')
                ? new SourceError('source_in_use', 'Another source was connected at the same moment.', 409)
                : new SourceError('account_in_use', 'This account cannot be connected here.', 409);
        }
    }

    /** Drop a connection's credential and token (a disconnect, a switch, a revocation the provider confirmed). */
    public function forget(SourceConnection $connection, ?string $error): void
    {
        $connection->forceFill([
            'access_token' => null,
            'credential' => null,
            'expires_at' => null,
            'disconnected_at' => now(),
            'last_error' => $error,
            'last_error_at' => $error === null ? null : now(),
            'paused_until' => null,
        ])->save();
    }

    public static function inUse(SourceProvider $active): SourceError
    {
        return new SourceError('source_in_use', 'Another source is connected: switch to replace it.', 409, ['active' => $active->value]);
    }
}
