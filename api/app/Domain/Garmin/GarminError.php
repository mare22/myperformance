<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Sources\SourceError;
use Carbon\CarbonImmutable;

/**
 * An anticipated refusal of the Garmin source: a code the screen translates, a
 * status and an English message. Never carries the key, a token or a response body. A pause
 * (Garmin said "too many", or a token exchange would come too soon) is `rate_limited` with
 * window `paused` and when it ends, so a sync run ends "partial" and the scheduler waits.
 */
final class GarminError extends SourceError
{
    public static function notEnabled(): self
    {
        return new self('not_enabled', 'Garmin is not available on this server yet.');
    }

    public static function notConnected(): self
    {
        return new self('not_connected', 'Garmin is not connected.');
    }

    public static function keyInvalid(): self
    {
        return new self('key_invalid', 'Garmin does not accept this Personal API key; create a new one in Garmin Connect.', 422);
    }

    public static function unavailable(): self
    {
        return new self('garmin_unavailable', 'Garmin is not answering properly; the next run tries again.', 502);
    }

    public static function unexpected(): self
    {
        return new self('garmin_error', 'Garmin answered with something unexpected.', 502);
    }

    public static function paused(CarbonImmutable $until, string $why = 'Garmin asked to wait before the next request.'): self
    {
        return new self('rate_limited', $why, 429, ['window' => 'paused', 'resumes_at' => $until->toIso8601String()]);
    }
}
