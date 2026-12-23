<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * The part of an athlete's profile the training analytics read: heart-rate anchors, threshold
 * pace and the zones as explicit bounds. Built from the database by Training\Derive\TrainingProfiles.
 *
 * Values are stored as given; the analytics apply the fallbacks themselves (a missing
 * or zero resting HR reads as 45 bpm in load, a zero max HR as no max HR).
 */
final class TrainingProfile
{
    /**
     * @param  list<HrZone>  $hrZones
     * @param  list<PaceZone>  $paceZones
     */
    public function __construct(
        public readonly ?float $hrMax = null,
        public readonly ?float $hrRest = null,
        public readonly ?float $hrThreshold = null,
        public readonly ?string $sex = null,
        public readonly ?float $thresholdPaceSPerKm = null,
        public readonly bool $useGap = true,
        public readonly array $hrZones = [],
        public readonly array $paceZones = [],
    ) {}
}
