<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Garmin\GarminProvider;
use App\Domain\Sources\Contracts\ActivityProvider;
use App\Domain\Strava\StravaProvider;
use App\Models\Enums\SourceProvider;
use App\Models\SourceConnection;
use App\Models\User;

/**
 * Which adapter speaks for a provider, and which source a user has: the
 * provider of their live connection - the database allows one.
 */
final class Providers
{
    public function get(SourceProvider $provider): ActivityProvider
    {
        return match ($provider) {
            SourceProvider::Strava => app(StravaProvider::class),
            SourceProvider::Garmin => app(GarminProvider::class),
        };
    }

    /** The user's live connection, or null when no source is connected. */
    public static function active(User $user): ?SourceConnection
    {
        return SourceConnection::forUser($user)->live()->first();
    }
}
