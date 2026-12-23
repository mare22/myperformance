<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

/**
 * Garmin's settings (config/garmin.php). There are no server credentials: each user pastes their
 * own Personal API key. `enabled` off: Garmin is not offered anywhere.
 */
final class GarminConfig
{
    public static function enabled(): bool
    {
        return (bool) config('garmin.enabled');
    }

    /** @throws GarminError not_enabled */
    public static function require(): void
    {
        if (! self::enabled()) {
            throw GarminError::notEnabled();
        }
    }

    public static function apiBase(): string
    {
        return rtrim((string) config('garmin.api_base'), '/');
    }

    public static function tokenUrl(): string
    {
        return self::apiBase().'/'.ltrim((string) config('garmin.token_path'), '/');
    }

    public static function timeout(): int
    {
        return max(1, (int) config('garmin.timeout_seconds'));
    }

    /** @return list<int> */
    public static function keyValidDays(): array
    {
        return array_values(array_map('intval', (array) config('garmin.key_valid_days')));
    }
}
