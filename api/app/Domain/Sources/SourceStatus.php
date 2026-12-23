<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Garmin\GarminConfig;
use App\Domain\Garmin\GarminProvider;
use App\Domain\Strava\StravaStatus;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\Enums\SyncSource;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\SyncRun;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * GET /api/v1/sources: which source this account's activities come from and what the settings
 * screen draws for each. Strava's block is the one
 * GET /api/v1/strava answers; Garmin's says the same things in the
 * same words. `switch.anchor` is where a switch made now would import from. Never a key, a
 * token or a raw count of Garmin's limits.
 */
final class SourceStatus
{
    /** @return array<string, mixed> */
    public static function for(User $user): array
    {
        return UserScope::actingAs($user, function () use ($user): array {
            $active = Providers::active($user);
            $anchor = Activity::query()->whereIn('source', [SourceProvider::Strava->value, SourceProvider::Garmin->value])->max('start_utc');

            return [
                'active' => $active?->provider->value,
                'providers' => [
                    'strava' => StravaStatus::for($user),
                    'garmin' => self::garmin($user),
                ],
                'switch' => ['anchor' => $anchor === null ? null : CarbonImmutable::parse((string) $anchor)->toIso8601String()],
            ];
        });
    }

    /** @return array<string, mixed> */
    public static function garmin(User $user): array
    {
        $enabled = GarminConfig::enabled();
        $connection = SourceConnection::query()->garmin()->first();
        $connected = $connection !== null && $connection->isLive();
        $adapter = app(GarminProvider::class);
        $last = SyncRun::query()->where('source', SyncSource::Garmin)->orderByDesc('started_at')->orderByDesc('id')->first();
        $paused = $connection?->paused_until !== null && $connection->paused_until->isFuture();

        return [
            'configured' => true,
            'available' => $enabled,
            'reason' => $enabled ? null : 'not_enabled',
            'connected' => $connected,
            'account' => $connection === null ? null : [
                'connected_at' => $connection->connected_at?->toIso8601String(),
                'disconnected_at' => $connection->disconnected_at?->toIso8601String(),
                'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
                'last_error' => $connection->last_error,
                'last_error_at' => $connection->last_error_at?->toIso8601String(),
                'import_from' => $connection->import_from?->toIso8601String(),
                'key_expires_at' => $connection->credential_expires_at?->toIso8601String(),
            ],
            'pending' => $connected ? SourceSync::pending($adapter) : null,
            'backfill' => $connected ? SourceSync::totals($adapter) : null,
            'rate_limit' => $connected ? ($paused
                ? ['state' => 'paused', 'window' => 'paused', 'until' => $connection->paused_until->toIso8601String()]
                : ['state' => 'ok', 'window' => null, 'until' => null]) : null,
            'last_run' => $last === null ? null : StravaStatus::run($last),
            'key_page' => (string) config('garmin.key_page'),
            'key_valid_days' => GarminConfig::keyValidDays(),
        ];
    }
}
