<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Push\EcKeys;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * The browser's side of Web Push, which the app never plays: decrypts what Aes128Gcm encrypted
 * (RFC 8291) and verifies what EcKeys signed. The keys are derived here on their own, so an error
 * in the sender's derivation cannot cancel itself out.
 */
final class WebPushReceiver
{
    /** A private key from its 32-byte scalar (the RFC's test vectors). */
    public static function privateFromScalar(string $d): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => $d]]);
        if ($key === false) {
            throw new InvalidArgumentException('not a P-256 private scalar');
        }

        return $key;
    }

    /** Decrypt one aes128gcm message with the browser's private key and auth secret. */
    public static function decrypt(string $message, OpenSSLAsymmetricKey $uaPrivate, string $authSecret): string
    {
        if (strlen($message) < 21) {
            throw new InvalidArgumentException('too short');
        }
        $salt = substr($message, 0, 16);
        $idLength = ord($message[20]);
        $asPublic = substr($message, 21, $idLength);
        $body = substr($message, 21 + $idLength);
        $shared = EcKeys::sharedSecret($uaPrivate, EcKeys::publicFromPoint($asPublic));

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".EcKeys::point($uaPrivate).$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $plain = openssl_decrypt(substr($body, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($body, -16));
        if ($plain === false) {
            throw new RuntimeException('authentication failed');
        }
        $plain = rtrim($plain, "\0");
        if ($plain === '' || $plain[-1] !== "\x02") {
            throw new RuntimeException('not a last record');
        }

        return substr($plain, 0, -1);
    }

    /** Verify a raw r || s ES256 signature. */
    public static function verifyEs256(string $input, string $raw, OpenSSLAsymmetricKey $public): bool
    {
        return strlen($raw) === 64 && openssl_verify($input, self::rawToDer($raw), $public, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function rawToDer(string $raw): string
    {
        $ints = '';
        foreach ([substr($raw, 0, 32), substr($raw, 32, 32)] as $part) {
            $part = ltrim($part, "\0");
            if ($part === '' || ord($part[0]) & 0x80) {
                $part = "\0".$part;
            }
            $ints .= "\x02".chr(strlen($part)).$part;
        }

        return "\x30".chr(strlen($ints)).$ints;
    }
}
