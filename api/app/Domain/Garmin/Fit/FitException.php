<?php

declare(strict_types=1);

namespace App\Domain\Garmin\Fit;

use RuntimeException;

/** A file that cannot be read as FIT: `reason` is invalid, truncated or crc. */
final class FitException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self('invalid', $message);
    }

    public static function truncated(): self
    {
        return new self('truncated', 'the FIT file ends in the middle of a record');
    }

    public static function crc(string $part): self
    {
        return new self('crc', "the FIT {$part} checksum does not match");
    }
}
