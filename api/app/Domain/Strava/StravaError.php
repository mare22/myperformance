<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Sources\SourceError;

/**
 * An anticipated refusal of the Strava feature: a stable snake_case code the screen translates,
 * an HTTP status and an English message. Never carries a token or a response body. A kind of
 * SourceError, so the provider-neutral run handles it like any source's.
 */
class StravaError extends SourceError
{
    public static function notConfigured(): self
    {
        return new self('not_configured', 'Strava is not configured on this server yet.');
    }

    public static function notConnected(): self
    {
        return new self('not_connected', 'Strava is not connected.');
    }

    public static function tokenInvalid(): self
    {
        return new self('token_invalid', 'Strava no longer accepts this connection; connect again.');
    }
}
