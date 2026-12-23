<?php

declare(strict_types=1);

namespace App\Domain\Push;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Message encryption for Web Push (RFC 8291) in the aes128gcm content coding (RFC 8188): ECDH on
 * P-256 with the browser's key, HKDF-SHA-256 keyed by the browser's auth secret, then AES-128-GCM
 * over one record. Done on PHP's OpenSSL extension (it has every primitive needed, so no library);
 * checked against RFC 8291 Appendix A in PushCryptoTest.
 *
 * The record is the payload, the 0x02 delimiter of a last record and no padding. The header is
 * salt (16) || record size (4, 4096) || key id length (1, 65) || the sender's public point (65).
 */
final class Aes128Gcm
{
    public const RECORD_SIZE = 4096;

    /**
     * @param  string  $uaPublic  the browser's p256dh, raw (65 bytes)
     * @param  string  $authSecret  the browser's auth secret, raw (16 bytes)
     * @param  OpenSSLAsymmetricKey|null  $ephemeral  the sender's one-time key (a fresh one when null; tests pass the RFC's)
     * @param  string|null  $salt  16 random bytes (tests pass the RFC's)
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?OpenSSLAsymmetricKey $ephemeral = null, ?string $salt = null): string
    {
        if (strlen($authSecret) !== 16) {
            throw new InvalidArgumentException('the auth secret must be 16 bytes');
        }
        if (strlen($payload) + 1 + 16 > self::RECORD_SIZE) {
            throw new InvalidArgumentException('the payload does not fit in one record');
        }
        $ephemeral ??= EcKeys::generate();
        $salt ??= random_bytes(16);
        $asPublic = EcKeys::point($ephemeral);
        $shared = EcKeys::sharedSecret($ephemeral, EcKeys::publicFromPoint($uaPublic));

        [$cek, $nonce] = self::keys($shared, $authSecret, $uaPublic, $asPublic, $salt);
        $tag = '';
        $ciphertext = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('AES-128-GCM failed');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(strlen($asPublic)).$asPublic.$ciphertext.$tag;
    }

    /** @return array{0: string, 1: string} the content-encryption key (16) and the nonce (12) */
    private static function keys(string $shared, string $authSecret, string $uaPublic, string $asPublic, string $salt): array
    {
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        return [$cek, $nonce];
    }
}
