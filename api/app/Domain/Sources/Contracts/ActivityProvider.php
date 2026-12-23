<?php

declare(strict_types=1);

namespace App\Domain\Sources\Contracts;

use App\Domain\Sources\Data\SyncLimits;
use App\Domain\Sources\SourceError;
use App\Models\Activity;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One activity source behind the same method names: what
 * SourceSync needs to run a sync of it. Strava (StravaProvider) and Garmin (GarminProvider)
 * implement it; the run itself, matching and writing are shared.
 */
interface ActivityProvider
{
    public function provider(): SourceProvider;

    /** A short name for logs and notes ("Strava"). */
    public function label(): string;

    /** @throws SourceError a refusal before anything is recorded (not configured) */
    public function guard(User $user): void;

    public function notConnected(): SourceError;

    public function client(SourceConnection $connection, ?int $requestCap): SourceClient;

    public function inbox(User $user): SourceInbox;

    public function limits(): SyncLimits;

    /** One run per user and provider at a time (a cache lock). */
    public function lockKey(User $user): string;

    /** @return Builder<Activity> the rows this provider created: the listing's anchor */
    public function ownRows(): Builder;

    /** @return Builder<Activity> own rows a complete listing vouches for: missing from it is deleted there */
    public function listedRows(): Builder;

    /** The provider's id of one of its own rows. */
    public function externalIdOf(Activity $activity): string;

    /** @return Builder<Activity> own rows whose detail is owed (never fetched, or asked for again) */
    public function detailsPending(): Builder;

    /** @return Builder<Activity> own rows that get a sample file */
    public function filesQuery(): Builder;

    /** @return Builder<Activity> own rows whose sample file is owed */
    public function filesPending(): Builder;

    /** @return array<string, mixed>|null the provider's limits as a run records them (counts.budget) */
    public function budgetSnapshot(): ?array;
}
