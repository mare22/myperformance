<?php

declare(strict_types=1);

namespace App\Domain\Push;

use OpenSSLAsymmetricKey;
use Throwable;

/**
 * The app's VAPID identity (RFC 8292): the private key from secrets/vapid-private.pem (config
 * push.vapid_key_file), the public key browsers subscribe with (`applicationServerKey`), and
 * the `Authorization: vapid t=<JWT>, k=<public key>` header signed per push-service origin.
 * Never logged, never returned; only the public half leaves the server.
 */
final class Vapid
{
    private static ?OpenSSLAsymmetricKey $key = null;

    private static ?string $keyFrom = null;

    public static function configured(): bool
    {
        try {
            self::key();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** The uncompressed public point, base64url: what PushManager.subscribe() takes. */
    public static function publicKey(): string
    {
        return Base64Url::encode(EcKeys::point(self::key()));
    }

    /** @return array{Authorization: string} for a request to $endpoint */
    public static function headers(string $endpoint, ?int $now = null): array
    {
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $header = Base64Url::encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = Base64Url::encode((string) json_encode([
            'aud' => $audience,
            'exp' => ($now ?? time()) + 12 * 3600,
            'sub' => (string) config('push.subject'),
        ], JSON_UNESCAPED_SLASHES));
        $signature = Base64Url::encode(EcKeys::signEs256("{$header}.{$claims}", self::key()));

        return ['Authorization' => "vapid t={$header}.{$claims}.{$signature}, k=".self::publicKey()];
    }

    /** @throws PushError not_configured */
    private static function key(): OpenSSLAsymmetricKey
    {
        $pem = config('push.vapid_private_pem');
        $from = is_string($pem) && $pem !== '' ? 'config:'.hash('sha256', $pem) : 'file:'.(string) config('push.vapid_key_file');
        if (self::$key !== null && self::$keyFrom === $from) {
            return self::$key;
        }
        if (! is_string($pem) || $pem === '') {
            $path = (string) config('push.vapid_key_file');
            $pem = is_readable($path) ? (string) @file_get_contents($path) : '';
        }
        $key = $pem === '' ? false : @openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new PushError('not_configured', 'Notifications are not configured on this server yet.');
        }
        EcKeys::point($key); // a P-256 key, or InvalidArgumentException
        self::$key = $key;
        self::$keyFrom = $from;

        return $key;
    }
}
