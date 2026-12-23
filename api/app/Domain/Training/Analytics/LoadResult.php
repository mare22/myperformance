<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * Every load flavour computed for one activity, and the one promoted to `load`.
 * `loadSource` is rtss | hrtss | duration | none.
 */
final class LoadResult
{
    public function __construct(
        public ?float $hrtss = null,
        public ?float $rtss = null,
        public ?float $trimp = null,
        public ?float $intensityFactor = null,
        public ?float $load = null,
        public string $loadSource = 'none',
    ) {}
}
