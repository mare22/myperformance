<?php

declare(strict_types=1);

namespace App\Domain\Sources\Contracts;

use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;
use Carbon\CarbonImmutable;

/**
 * One connected account's API for one sync run. Every request goes through the
 * provider's own limits (Strava's shared budget, Garmin's token rules) and counts toward the run's
 * share; a spent limit throws the provider's rate-limit error, never sleeps.
 */
interface SourceClient
{
    /**
     * One complete listing of the activities that start at or after $since (null: the whole
     * history), newest first. Only a listing that ran to its end may be used to find deletions.
     *
     * @return iterable<ListedActivity>
     */
    public function listSince(?CarbonImmutable $since): iterable;

    /**
     * The provider's detail record of one activity, or null when it is gone (404).
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $externalId): ?array;

    /** The activity's samples as the provider keeps them, RawFile::none() when it has none, null when the activity is gone. */
    public function file(string $externalId): ?RawFile;

    /** Requests this client has made so far (the run's `requests`). */
    public function requests(): int;
}
