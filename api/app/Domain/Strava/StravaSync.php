<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Sources\SourceSync;
use App\Models\Enums\SourceProvider;
use App\Models\User;

/**
 * One Strava sync run for one user: the provider-neutral run
 * (App\Domain\Sources\SourceSync) with Strava's adapter (StravaProvider), which carry the rules:
 * summaries, details and streams newest first, raw first through the importers, the shared
 * budget, the run's share, one run per user. StravaSyncJob, the command and the status screen
 * call this class.
 */
final class StravaSync
{
    public function __construct(private readonly SourceSync $sync) {}

    /**
     * @return array{status: string, sync_run_id: ?int, counts: array<string, mixed>, note: ?string}
     *
     * @throws StravaError not_configured, not_connected (before anything is recorded)
     */
    public function run(User $user, string $mode = 'scheduled'): array
    {
        return $this->sync->run($user, SourceProvider::Strava, $mode);
    }

    /**
     * What the backfill still owes for the user in context.
     *
     * @return array{details: int, streams: int}
     */
    public static function pending(): array
    {
        return SourceSync::pending(app(StravaProvider::class));
    }

    /**
     * The backfill's denominators beside pending().
     *
     * @return array{activities: int, streams: int}
     */
    public static function totals(): array
    {
        return SourceSync::totals(app(StravaProvider::class));
    }
}
