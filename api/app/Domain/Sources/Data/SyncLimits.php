<?php

declare(strict_types=1);

namespace App\Domain\Sources\Data;

/** How much one sync run of a provider may do (config/strava.php, config/garmin.php). */
final readonly class SyncLimits
{
    public function __construct(
        public int $detailsPerRun,
        public int $filesPerRun,
        public int $maxRequestsPerRun,
        public int $overlapDays,
    ) {}
}
