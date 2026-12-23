<?php

declare(strict_types=1);

namespace App\Domain\Strava;

/**
 * The Strava API application's credentials, read from secrets/strava.env (mounted at
 * config strava.env_file) when first needed, never from api/.env and never logged. Tests set
 * config strava.credentials instead. Without a client id and secret the feature is
 * "not_configured": the status says so and every write is refused.
 */
final class StravaConfig
{
    /** @var array<string, string>|null */
    private static ?array $file = null;

    private static ?string $fileKey = null;

    public static function configured(): bool
    {
        return self::clientId() !== null && self::clientSecret() !== null;
    }

    /** The verify token is needed for the webhook only; connect and sync work without it. */
    public static function webhookConfigured(): bool
    {
        return self::configured() && self::verifyToken() !== null;
    }

    public static function clientId(): ?string
    {
        return self::value('client_id', 'STRAVA_CLIENT_ID');
    }

    public static function clientSecret(): ?string
    {
        return self::value('client_secret', 'STRAVA_CLIENT_SECRET');
    }

    public static function verifyToken(): ?string
    {
        return self::value('verify_token', 'STRAVA_VERIFY_TOKEN');
    }

    /** The webhook subscription this application created (not a secret), or null if unknown. */
    public static function subscriptionId(): ?int
    {
        $value = self::value('subscription_id', 'STRAVA_WEBHOOK_SUBSCRIPTION_ID');

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    /** @throws StravaError not_configured */
    public static function require(): void
    {
        if (! self::configured()) {
            throw StravaError::notConfigured();
        }
    }

    public static function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').(string) config('strava.redirect_path');
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/strava/webhook';
    }

    /** @return list<string> */
    public static function scopes(): array
    {
        return array_values((array) config('strava.scopes'));
    }

    private static function value(string $key, string $envName): ?string
    {
        $override = config('strava.credentials');
        if (is_array($override)) {
            $value = $override[$key] ?? null;

            return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        }
        $value = self::file()[$envName] ?? null;

        return $value !== null && $value !== '' ? $value : null;
    }

    /** @return array<string, string> */
    private static function file(): array
    {
        $path = (string) config('strava.env_file');
        $stamp = @filemtime($path);
        $key = $path.'|'.($stamp === false ? 'absent' : (string) $stamp);
        if (self::$file !== null && self::$fileKey === $key) {
            return self::$file;
        }
        self::$fileKey = $key;
        self::$file = [];
        if ($stamp === false || ! is_readable($path)) {
            return self::$file;
        }
        foreach (preg_split('/\R/', (string) @file_get_contents($path)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = array_map('trim', explode('=', $line, 2));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            self::$file[$name] = $value;
        }

        return self::$file;
    }
}
