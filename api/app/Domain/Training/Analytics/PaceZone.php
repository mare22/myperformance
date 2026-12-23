<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/** A pace zone as explicit bounds in seconds per km: fast (smaller) inclusive, slow exclusive. */
final class PaceZone
{
    public function __construct(
        public readonly int $index,
        public readonly string $name,
        public readonly float $fastSPerKm,
        public readonly float $slowSPerKm,
    ) {}
}
