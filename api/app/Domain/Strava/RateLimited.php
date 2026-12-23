<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use Carbon\CarbonImmutable;

/**
 * Strava's budget is spent (or it answered 429): nothing more is asked until `resumesAt`. A run
 * stops cleanly on it - what it fetched is kept, and the next scheduled run resumes there.
 */
final class RateLimited extends StravaError
{
    public function __construct(string $window, public readonly CarbonImmutable $resumesAt, string $why)
    {
        parent::__construct('rate_limited', $why, 429, ['window' => $window, 'resumes_at' => $resumesAt->toIso8601String()]);
    }
}
