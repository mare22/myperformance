<?php

declare(strict_types=1);

namespace App\Domain\Push;

use InvalidArgumentException;

/** Unpadded base64url, as the whole Web Push family (RFC 8291, 8292, the browser's keys) uses it. */
final class Base64Url
{
    public static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @throws InvalidArgumentException when it is not base64url */
    public static function decode(string $text): string
    {
        $text = trim($text);
        if ($text === '' || preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $text) !== 1) {
            throw new InvalidArgumentException('not base64url');
        }
        $decoded = base64_decode(strtr(rtrim($text, '='), '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('not base64url');
        }

        return $decoded;
    }
}
