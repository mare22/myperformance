<?php

declare(strict_types=1);

namespace App\Domain\Sources\Data;

use Carbon\CarbonImmutable;

/**
 * One activity as a provider's listing names it: its id and start (the engine keeps nothing that
 * started at or before a switch anchor), plus the raw summary to stage.
 */
final readonly class ListedActivity
{
    /**
     * @param  string  $externalId  the provider's id, as a string (Strava ids may need all 64 bits)
     * @param  array<string, mixed>  $raw  the summary exactly as the provider sent it
     */
    public function __construct(
        public string $externalId,
        public CarbonImmutable $startUtc,
        public array $raw,
    ) {}
}
