<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Sources\Contracts\ActivityProvider;
use App\Domain\Sources\Contracts\SourceClient;
use App\Domain\Sources\Contracts\SourceInbox;
use App\Domain\Sources\Data\Grant;
use App\Domain\Sources\Data\SyncLimits;
use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSwitch;
use App\Jobs\Sources\SourceSyncJob;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * Garmin behind the provider-neutral interface, through the
 * user's own Personal API key. A Garmin row is one the Garmin sync created (source garmin, its
 * garmin_activity_id); the listing is Garmin's activity list (GarminClient), the staging
 * GarminInbox, the samples Garmin's original FIT file.
 */
final class GarminProvider implements ActivityProvider
{
    public function __construct(private readonly GarminTokens $tokens, private readonly SourceSwitch $switch) {}

    public function provider(): SourceProvider
    {
        return SourceProvider::Garmin;
    }

    public function label(): string
    {
        return 'Garmin';
    }

    public function guard(User $user): void
    {
        GarminConfig::require();
    }

    public function notConnected(): SourceError
    {
        return GarminError::notConnected();
    }

    public function client(SourceConnection $connection, ?int $requestCap): SourceClient
    {
        $timezone = User::query()->whereKey($connection->user_id)->value('timezone') ?: config('app.timezone');

        return new GarminClient($this->tokens, $connection, $requestCap, (string) $timezone);
    }

    public function inbox(User $user): SourceInbox
    {
        return new GarminInbox($user);
    }

    public function limits(): SyncLimits
    {
        return new SyncLimits(
            (int) config('garmin.details_per_run'),
            (int) config('garmin.files_per_run'),
            (int) config('garmin.max_requests_per_run'),
            (int) config('garmin.relist_overlap_days'),
        );
    }

    public function lockKey(User $user): string
    {
        return 'garmin:sync:'.$user->getKey();
    }

    public function ownRows(): Builder
    {
        return Activity::query()->where('source', SourceProvider::Garmin->value)->whereNotNull('garmin_activity_id');
    }

    public function listedRows(): Builder
    {
        return $this->ownRows();
    }

    public function externalIdOf(Activity $activity): string
    {
        return (string) $activity->garmin_activity_id;
    }

    public function detailsPending(): Builder
    {
        return $this->ownRows()->whereNull('detail_synced_at');
    }

    public function filesQuery(): Builder
    {
        return $this->ownRows()->where(fn ($q) => $q->whereNull('manual')->orWhere('manual', false));
    }

    public function filesPending(): Builder
    {
        return $this->filesQuery()->whereNull('streams_synced_at');
    }

    public function budgetSnapshot(): ?array
    {
        return ['token_exchanges_this_hour' => RateLimiter::attempts(GarminTokens::EXCHANGES_KEY)];
    }

    /**
     * Check a pasted key with one exchange and connect it (switching from Strava when $replace).
     * The key is never logged, returned or stored anywhere but encrypted on the connection.
     *
     * @return array{0: SourceConnection, 1: ?SourceConnection} the connection and what it replaced
     *
     * @throws SourceError not_enabled, key_invalid, garmin_account_in_use, source_in_use, rate_limited, garmin_unavailable
     */
    public function connect(User $user, #[SensitiveParameter] string $key, int $validDays, bool $replace): array
    {
        GarminConfig::require();
        $existing = SourceConnection::forUser($user)->live()->first();
        if ($existing !== null && $existing->provider !== SourceProvider::Garmin && ! $replace) {
            throw SourceSwitch::inUse($existing->provider); // before a single request to Garmin
        }
        $grant = $this->grant($key, $validDays);
        $this->refuseAccountElsewhere($user, $grant);
        try {
            [$connection, $previous] = $this->switch->connect($user, SourceProvider::Garmin, $grant, $replace);
        } catch (SourceError $e) {
            throw $e->errorCode === 'account_in_use' ? self::accountInUse() : $e;
        }
        SourceSyncJob::dispatch((int) $user->getKey(), SourceProvider::Garmin->value, 'connect');

        return [$connection, $previous];
    }

    /**
     * A new key for the connected Garmin account (the old one expires): checked with one exchange;
     * it must be the same Garmin account.
     *
     * @throws SourceError not_connected, key_invalid, key_other_account, rate_limited, garmin_unavailable
     */
    public function replaceKey(User $user, #[SensitiveParameter] string $key, int $validDays): SourceConnection
    {
        GarminConfig::require();
        $connection = SourceConnection::forUser($user)->garmin()->live()->first() ?? throw GarminError::notConnected();
        $grant = $this->grant($key, $validDays);
        if ($grant->externalAccountId !== null && $connection->external_account_id !== null && $grant->externalAccountId !== $connection->external_account_id) {
            throw new GarminError('key_other_account', 'This key belongs to another Garmin account; disconnect first to connect that one.', 422);
        }
        $connection->forceFill([
            'credential' => $grant->credential, 'access_token' => $grant->accessToken, 'expires_at' => $grant->expiresAt,
            'credential_expires_at' => $grant->credentialExpiresAt, 'token_refreshed_at' => now(), 'last_error' => null,
            'last_error_at' => null, 'paused_until' => null, 'failures' => 0,
            'external_account_id' => $connection->external_account_id ?? $grant->externalAccountId,
        ])->save();

        return $connection;
    }

    /** Forget the key and the token (Garmin has no revocation call: the user deletes the key in Garmin Connect). */
    public function disconnect(User $user): void
    {
        $connection = SourceConnection::forUser($user)->garmin()->live()->first() ?? throw GarminError::notConnected();
        $this->switch->forget($connection, null);
    }

    private function grant(#[SensitiveParameter] string $key, int $validDays): Grant
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 4096) {
            throw GarminError::keyInvalid();
        }
        $token = GarminTokens::request($key);

        return new Grant(
            $token['account_id'],
            $key,
            $token['access_token'],
            $token['expires_at'],
            now()->toImmutable()->addDays($validDays),
        );
    }

    private function refuseAccountElsewhere(User $user, Grant $grant): void
    {
        if ($grant->externalAccountId !== null && SourceConnection::acrossUsers()->garmin()
            ->where('external_account_id', $grant->externalAccountId)->where('user_id', '!=', $user->getKey())->exists()) {
            throw self::accountInUse();
        }
    }

    private static function accountInUse(): GarminError
    {
        return new GarminError('garmin_account_in_use', 'This Garmin account cannot be connected here.', 409);
    }
}
