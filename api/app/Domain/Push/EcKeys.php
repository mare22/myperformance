<?php

declare(strict_types=1);

namespace App\Domain\Push;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * P-256 (prime256v1) keys through PHP's own OpenSSL extension: generation, the raw uncompressed
 * point (65 bytes, 0x04 || X || Y) that Web Push exchanges, a public key from such a point (as a
 * SubjectPublicKeyInfo PEM), ECDH, and ES256 signatures as JOSE wants them (raw r || s, never DER).
 */
final class EcKeys
{
    /** DER prefix of a P-256 SubjectPublicKeyInfo, followed by the 65-byte point. */
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function generate(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new RuntimeException('cannot generate a P-256 key');
        }

        return $key;
    }

    /** The uncompressed point of a (private or public) key: 65 bytes. */
    public static function point(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        $ec = is_array($details) ? ($details['ec'] ?? null) : null;
        if (! is_array($ec) || ($ec['curve_name'] ?? null) !== 'prime256v1' || ! isset($ec['x'], $ec['y'])) {
            throw new InvalidArgumentException('not a P-256 key');
        }

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /** A public key from a 65-byte uncompressed point; refuses anything that is not on the curve. */
    public static function publicFromPoint(string $point): OpenSSLAsymmetricKey
    {
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            throw new InvalidArgumentException('not an uncompressed P-256 point');
        }
        $der = hex2bin(self::SPKI_PREFIX).$point;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new InvalidArgumentException('not a point on P-256');
        }

        return $key;
    }

    /** ECDH: the 32-byte shared secret. */
    public static function sharedSecret(OpenSSLAsymmetricKey $private, OpenSSLAsymmetricKey $public): string
    {
        $secret = openssl_pkey_derive($public, $private, 32);
        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('ECDH failed');
        }

        return $secret;
    }

    /** ES256 (ECDSA P-256 + SHA-256) as JOSE wants it: 64 bytes r || s. */
    public static function signEs256(string $input, OpenSSLAsymmetricKey $private): string
    {
        if (! openssl_sign($input, $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('ES256 signing failed');
        }

        return self::derToRaw($der);
    }

    /** DER SEQUENCE { INTEGER r, INTEGER s } -> r || s, each left-padded to 32 bytes. */
    public static function derToRaw(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('not a DER signature');
        }
        $len = ord($der[$offset++]);
        if ($len & 0x80) {
            $offset += $len & 0x7F;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++]) !== 0x02) {
                throw new RuntimeException('not a DER signature');
            }
            $n = ord($der[$offset++]);
            $int = ltrim(substr($der, $offset, $n), "\0");
            $offset += $n;
            if (strlen($int) > 32) {
                throw new RuntimeException('not a P-256 signature');
            }
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        }

        return $out;
    }
}
