<?php

namespace Tests\Support;

use App\Domain\Garmin\Fit\FitDecoder;
use App\Domain\Garmin\Fit\FitProfile;
use InvalidArgumentException;

/**
 * Writes synthetic FIT files for tests, so no real recording is ever
 * committed. Messages and fields are named as in FitProfile and given in real units
 * (metres, m/s, Unix seconds, degrees through semicircles()); null writes FIT's "invalid" pattern.
 *
 *   $fit = (new FitBuilder)
 *       ->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 4315, 'time_created' => $t0])
 *       ->message('record', ['timestamp' => $t0, 'heart_rate' => 120, 'distance' => 0.0])
 *       ->bytes();
 *
 * Options a test can turn on: big-endian definitions, compressed-timestamp headers for messages
 * that follow a full timestamp within 31 s, a developer field in every definition, a broken CRC.
 */
final class FitBuilder
{
    private string $data = '';

    /** @var array<string, int> definition signature => local message type */
    private array $locals = [];

    /** @var array<int, string> local message type => the signature last defined there */
    private array $defined = [];

    private ?int $lastTime = null; // raw FIT seconds

    public function __construct(
        private readonly bool $bigEndian = false,
        private bool $compressed = false,
        private readonly bool $developerField = false,
        private readonly int $headerSize = 14,
    ) {}

    /** Turn compressed-timestamp headers on or off for the messages that follow. */
    public function compressed(bool $on = true): self
    {
        $this->compressed = $on;

        return $this;
    }

    /**
     * Append one message. Field values in real units; a field FitProfile does not know is refused.
     *
     * @param  array<string, mixed>  $fields
     */
    public function message(string $name, array $fields): self
    {
        $global = FitProfile::messageNumber($name) ?? throw new InvalidArgumentException("unknown message {$name}");
        $specs = [];
        foreach ($fields as $field => $value) {
            $specs[$field] = FitProfile::field($name, $field) ?? throw new InvalidArgumentException("unknown field {$name}.{$field}");
        }

        $time = null;
        if (array_key_exists('timestamp', $fields) && $fields['timestamp'] !== null) {
            $time = (int) $fields['timestamp'] - FitProfile::EPOCH;
        }
        $compress = $this->compressed && $time !== null && $this->lastTime !== null
            && $time >= $this->lastTime && $time - $this->lastTime < 32;
        if ($compress) {
            unset($specs['timestamp'], $fields['timestamp']);
        }

        $layout = [];
        foreach ($specs as $field => [$num, $base]) {
            $layout[] = [$num, $this->size($base, $fields[$field]), FitProfile::BASE_BYTE[$base]];
        }
        $signature = $global.'|'.json_encode($layout).($compress ? '|c' : '');
        $local = $this->locals[$signature] ??= $this->nextLocal($compress);
        if ($compress && $local > 3) {
            throw new InvalidArgumentException('a compressed timestamp needs a local message type of 3 or less');
        }
        if (($this->defined[$local] ?? null) !== $signature) {
            $this->define($local, $global, $layout);
            $this->defined[$local] = $signature;
        }

        if ($compress) {
            $this->data .= chr(0x80 | ($local << 5) | ($time & 0x1F));
            $this->lastTime = $time;
        } else {
            $this->data .= chr($local);
            if ($time !== null) {
                $this->lastTime = $time;
            }
        }
        foreach ($specs as $field => [$num, $base, $scale, $offset, $kind]) {
            $this->data .= $this->encode($fields[$field], $base, $scale, $offset, $kind, $this->size($base, $fields[$field]));
        }
        if ($this->developerField) {
            $this->data .= "\xAB\xCD";
        }

        return $this;
    }

    /** The file: header, records and CRC; `$breakCrc` writes a wrong file CRC. */
    public function bytes(bool $breakCrc = false): string
    {
        $header = pack('CCvV', $this->headerSize, 0x20, 2132, strlen($this->data)).'.FIT';
        if ($this->headerSize === 14) {
            $header .= pack('v', FitDecoder::crc($header));
        }
        $file = $header.$this->data;
        $crc = FitDecoder::crc($file);

        return $file.pack('v', $breakCrc ? $crc ^ 0xFFFF : $crc);
    }

    /** Degrees as FIT semicircles. */
    public static function semicircles(float $degrees): int
    {
        return (int) round($degrees * (2 ** 31) / 180);
    }

    private function nextLocal(bool $compress): int
    {
        $used = array_values($this->locals);
        for ($i = $compress ? 0 : 4; $i < 16; $i++) {
            if (! in_array($i, $used, true)) {
                return $i;
            }
        }
        for ($i = 0; $i < 4; $i++) {
            if (! in_array($i, $used, true)) {
                return $i;
            }
        }
        throw new InvalidArgumentException('more than 16 message layouts in one synthetic file');
    }

    /** @param  list<array{0: int, 1: int, 2: int}>  $layout */
    private function define(int $local, int $global, array $layout): void
    {
        $this->data .= chr(0x40 | ($this->developerField ? 0x20 : 0) | $local);
        $this->data .= "\x00".chr($this->bigEndian ? 1 : 0).pack($this->bigEndian ? 'n' : 'v', $global).chr(count($layout));
        foreach ($layout as [$num, $size, $baseByte]) {
            $this->data .= chr($num).chr($size).chr($baseByte);
        }
        if ($this->developerField) {
            $this->data .= "\x01".chr(0).chr(2).chr(0); // one developer field, 2 bytes
        }
    }

    private function size(string $base, mixed $value): int
    {
        if ($base === 'string') {
            return is_string($value) ? strlen($value) + 1 : 1;
        }

        return FitProfile::BASE[array_search($base, array_column(FitProfile::BASE, 0), true)][1];
    }

    private function encode(mixed $value, string $base, int|float $scale, int|float $offset, ?string $kind, int $size): string
    {
        if ($base === 'string') {
            return str_pad((string) ($value ?? ''), $size, "\0");
        }
        if ($value === null) {
            return $this->invalid($base);
        }
        $raw = $kind === 'time' || $kind === 'local_time'
            ? (int) $value - FitProfile::EPOCH
            : (int) round(($value + $offset) * $scale);
        $be = $this->bigEndian;

        return match ($base) {
            'enum', 'uint8', 'uint8z', 'sint8' => chr($raw & 0xFF),
            'uint16', 'uint16z', 'sint16' => pack($be ? 'n' : 'v', $raw & 0xFFFF),
            'uint32', 'uint32z', 'sint32' => pack($be ? 'N' : 'V', $raw & 0xFFFFFFFF),
            default => throw new InvalidArgumentException("cannot encode {$base}"),
        };
    }

    private function invalid(string $base): string
    {
        $be = $this->bigEndian;

        return match ($base) {
            'enum', 'uint8' => "\xFF",
            'sint8' => "\x7F",
            'uint8z' => "\x00",
            'uint16' => "\xFF\xFF",
            'sint16' => $be ? "\x7F\xFF" : "\xFF\x7F",
            'uint16z' => "\x00\x00",
            'uint32' => "\xFF\xFF\xFF\xFF",
            'sint32' => $be ? "\x7F\xFF\xFF\xFF" : "\xFF\xFF\xFF\x7F",
            'uint32z' => "\x00\x00\x00\x00",
            default => throw new InvalidArgumentException("no invalid pattern for {$base}"),
        };
    }
}
