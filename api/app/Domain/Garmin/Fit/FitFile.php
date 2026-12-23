<?php

declare(strict_types=1);

namespace App\Domain\Garmin\Fit;

/**
 * A decoded FIT file: the messages FitProfile reads, by name, in file order. A field the file left
 * invalid (FIT's "no value") is null, never 0; times are Unix seconds (`local_time` fields count
 * the same seconds on the local wall clock).
 */
final readonly class FitFile
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $messages
     * @param  int  $files  FIT files chained in the bytes (usually 1)
     */
    public function __construct(
        public array $messages,
        public int $files = 1,
        public ?int $protocolVersion = null,
        public ?int $profileVersion = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(string $name): array
    {
        return $this->messages[$name] ?? [];
    }

    /** @return array<string, mixed>|null */
    public function first(string $name): ?array
    {
        return $this->messages[$name][0] ?? null;
    }

    /** @return list<array<string, mixed>> the samples, in file order */
    public function records(): array
    {
        return $this->all('record');
    }

    /** @return list<array<string, mixed>> */
    public function laps(): array
    {
        return $this->all('lap');
    }

    /** @return list<array<string, mixed>> */
    public function sessions(): array
    {
        return $this->all('session');
    }

    /**
     * Local minus UTC in seconds, from the activity message (`local_timestamp` beside its
     * `timestamp`), or null when the file does not say.
     */
    public function utcOffsetSeconds(): ?int
    {
        $activity = $this->first('activity');
        $local = $activity['local_timestamp'] ?? null;
        $utc = $activity['timestamp'] ?? null;

        return is_int($local) && is_int($utc) ? $local - $utc : null;
    }

    /**
     * The device that made the file: file_id's maker and product, else the creator's device_info
     * (device_index 0).
     *
     * @return array{manufacturer: ?int, product: ?int, product_name: ?string}
     */
    public function creator(): array
    {
        $file = $this->first('file_id') ?? [];
        $device = null;
        foreach ($this->all('device_info') as $info) {
            if (($info['device_index'] ?? null) === FitProfile::CREATOR) {
                $device = $info;
                break;
            }
        }
        $pick = fn (string $key) => $file[$key] ?? ($device[$key] ?? null);

        return [
            'manufacturer' => is_int($pick('manufacturer')) ? $pick('manufacturer') : null,
            'product' => is_int($pick('product')) ? $pick('product') : null,
            'product_name' => is_string($pick('product_name')) ? $pick('product_name') : null,
        ];
    }
}
