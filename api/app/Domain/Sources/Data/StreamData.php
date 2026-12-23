<?php

declare(strict_types=1);

namespace App\Domain\Sources\Data;

/**
 * One activity's samples in the app's own stream shape (the keys Strava uses: time, distance,
 * heartrate, altitude, velocity_smooth, grade_smooth, cadence, watts, temp, latlng), aligned to
 * `time`, with null where a sample is missing - never 0. Only channels that were recorded are
 * present. Laps, splits and best efforts are rows in the shapes ActivityMapper returns
 * (keyed by their 1-based index); null means "this file says nothing about them".
 */
final readonly class StreamData
{
    /**
     * @param  array<string, list<mixed>>  $channels
     * @param  array<int, array<string, mixed>>  $laps
     * @param  array<int, array<string, mixed>>|null  $splits
     * @param  array<int, array<string, mixed>>|null  $bestEfforts
     * @param  ?string  $deviceName  "Garmin Forerunner 965", or null when the file does not say
     * @param  ?int  $utcOffsetS  local minus UTC, as the file records it
     */
    public function __construct(
        public array $channels,
        public array $laps = [],
        public ?array $splits = null,
        public ?array $bestEfforts = null,
        public ?string $deviceName = null,
        public ?int $utcOffsetS = null,
    ) {}

    public function sampleCount(): int
    {
        return count($this->channels['time'] ?? []);
    }

    public function isEmpty(): bool
    {
        return $this->sampleCount() === 0;
    }

    /**
     * The stream file's payload, the shape RawInbox writes for Strava (`{streams, fetched, empty}`,
     * a channel as a bare list), so StreamImporter and RawStore::streams() read both alike.
     *
     * @return array{streams: array<string, list<mixed>>|object, fetched: string, empty: bool}
     */
    public function payload(string $fetchedAt): array
    {
        return [
            'streams' => $this->isEmpty() ? new \stdClass : $this->channels,
            'fetched' => $fetchedAt,
            'empty' => $this->isEmpty(),
        ];
    }
}
