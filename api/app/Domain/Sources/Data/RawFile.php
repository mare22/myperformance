<?php

declare(strict_types=1);

namespace App\Domain\Sources\Data;

use InvalidArgumentException;

/**
 * What a provider answered for an activity's samples, before anything is parsed: Strava's streams
 * (JSON keyed by type) or Garmin's original FIT bytes. `empty` says the provider had none (a manual
 * entry, a sport without streams), which is a fact to keep, not a missing file.
 */
final readonly class RawFile
{
    public const STRAVA_STREAMS = 'strava_streams';

    public const FIT = 'fit';

    /** @param  array<string, mixed>|string|null  $payload */
    private function __construct(
        public string $kind,
        public array|string|null $payload,
        public bool $empty,
    ) {}

    /** @param  array<string, mixed>|null  $streams  null or [] = Strava had none */
    public static function stravaStreams(?array $streams): self
    {
        $empty = $streams === null || $streams === [];

        return new self(self::STRAVA_STREAMS, $empty ? null : $streams, $empty);
    }

    public static function fit(string $bytes): self
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('a FIT file has bytes; use none() when there is no file');
        }

        return new self(self::FIT, $bytes, false);
    }

    /** The provider has no samples for this activity. */
    public static function none(string $kind): self
    {
        if (! in_array($kind, [self::STRAVA_STREAMS, self::FIT], true)) {
            throw new InvalidArgumentException("unknown raw file kind: {$kind}");
        }

        return new self($kind, null, true);
    }
}
