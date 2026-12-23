<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/** A heart-rate zone as explicit bounds: lo inclusive, hi exclusive (INF for the open top zone). */
final class HrZone
{
    public function __construct(
        public readonly int $index,
        public readonly string $name,
        public readonly float $lo,
        public readonly float $hi,
    ) {}
}
