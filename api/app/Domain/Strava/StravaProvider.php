<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Sources\Contracts\ActivityProvider;
use App\Domain\Sources\Contracts\SourceClient;
use App\Domain\Sources\Contracts\SourceInbox;
use App\Domain\Sources\Data\SyncLimits;
use App\Domain\Sources\SourceError;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Strava behind the provider-neutral interface: the queries and rules of a
 * Strava sync. A Strava row is one with a strava_id;
 * the listing is Strava's activity list (StravaClient), the staging the
 * import snapshot's layout (RawInbox), the limits Strava's shared budget (Budget).
 */
final class StravaProvider implements ActivityProvider
{
    public function __construct(private readonly TokenManager $tokens) {}

    public function provider(): SourceProvider
    {
        return SourceProvider::Strava;
    }

    public function label(): string
    {
        return 'Strava';
    }

    public function guard(User $user): void
    {
        StravaConfig::require();
    }

    public function notConnected(): SourceError
    {
        return StravaError::notConnected();
    }

    public function client(SourceConnection $connection, ?int $requestCap): SourceClient
    {
        return new StravaClient($this->tokens, $connection, $requestCap);
    }

    public function inbox(User $user): SourceInbox
    {
        return new RawInbox($user);
    }

    public function limits(): SyncLimits
    {
        return new SyncLimits(
            (int) config('strava.details_per_run'),
            (int) config('strava.streams_per_run'),
            (int) config('strava.max_requests_per_run'),
            (int) config('strava.relist_overlap_days'),
        );
    }

    public function lockKey(User $user): string
    {
        return 'strava:sync:'.$user->getKey();
    }

    public function ownRows(): Builder
    {
        return Activity::query()->whereNotNull('strava_id');
    }

    public function listedRows(): Builder
    {
        return Activity::query()->whereNotNull('strava_id')->where('source', 'strava');
    }

    public function externalIdOf(Activity $activity): string
    {
        return (string) $activity->strava_id;
    }

    public function detailsPending(): Builder
    {
        return $this->listedRows()->whereNull('detail_synced_at');
    }

    public function filesQuery(): Builder
    {
        return $this->listedRows()
            ->where(fn ($q) => $q->whereNull('manual')->orWhere('manual', false))
            ->whereNotIn('sport_type', (array) config('strava.no_stream_sports'));
    }

    public function filesPending(): Builder
    {
        return $this->filesQuery()->whereNull('streams_synced_at');
    }

    public function budgetSnapshot(): ?array
    {
        return Budget::snapshot();
    }
}
