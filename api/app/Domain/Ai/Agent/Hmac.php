<?php

declare(strict_types=1);

namespace App\Domain\Ai\Agent;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * HMAC-SHA256 signing between Laravel and mp-agent, both directions - the same scheme as
 * agent/src/hmac.mjs:
 *
 *   X-MP-Timestamp  unix seconds        X-MP-Nonce  16-64 of [A-Za-z0-9_-], never reused
 *   X-MP-Signature  "v1=" + hex HMAC-SHA256(key, "v1\nMETHOD\npath\ntimestamp\nnonce\nsha256hex(body)")
 *
 * Which key: Laravel -> mp-agent (POST /runs, DELETE) with the shared key file (compose secret
 * mp_agent_hmac; the smoke worker's own file, mp_agent_smoke_hmac, for a throwaway account's
 * runs: AgentClient); mp-agent -> Laravel (a run's events) with that run's own key only
 * (RunCallbackKey), never the shared one. A key file holds one key per line, 32 characters or
 * more; the first signs, any verifies, so a key rotates without downtime. A key never leaves
 * this class: not in a log line, an exception message or a response.
 */
final class Hmac
{
    public const HEADER_TS = 'X-MP-Timestamp';

    public const HEADER_NONCE = 'X-MP-Nonce';

    public const HEADER_SIG = 'X-MP-Signature';

    private const NONCE = '/^[A-Za-z0-9_-]{16,64}$/';

    /** @var array<string, list<string>> key file => its keys */
    private static array $fileKeys = [];

    /**
     * The keys of a key file: the shared one by default (ai.agent.hmac_file, or ai.agent.hmac_keys
     * in tests).
     *
     * @return list<string>
     */
    public static function keys(?string $file = null): array
    {
        $configured = config('ai.agent.hmac_keys');
        if ($file === null && is_array($configured) && $configured !== []) {
            return array_values(array_map('strval', $configured));
        }
        $file ??= (string) config('ai.agent.hmac_file');
        if (isset(self::$fileKeys[$file])) {
            return self::$fileKeys[$file];
        }
        $raw = is_readable($file) ? (string) file_get_contents($file) : '';
        $keys = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_starts_with($line, '#') && strlen($line) >= 32) {
                $keys[] = $line;
            }
        }
        if ($keys === []) {
            throw new RuntimeException('No HMAC key for the AI worker (config ai.agent.hmac_file).');
        }

        return self::$fileKeys[$file] = $keys;
    }

    public static function canonical(string $method, string $path, string $ts, string $nonce, string $body): string
    {
        return implode("\n", ['v1', strtoupper($method), $path, $ts, $nonce, hash('sha256', $body)]);
    }

    /**
     * Headers for a request Laravel sends to mp-agent.
     *
     * @return array<string, string>
     */
    public static function sign(string $method, string $path, string $body, ?int $now = null, ?string $keyFile = null): array
    {
        $ts = (string) ($now ?? time());
        $nonce = bin2hex(random_bytes(16));
        $sig = hash_hmac('sha256', self::canonical($method, $path, $ts, $nonce, $body), self::keys($keyFile)[0]);

        return [self::HEADER_TS => $ts, self::HEADER_NONCE => $nonce, self::HEADER_SIG => 'v1='.$sig];
    }

    /**
     * Check a signed request mp-agent sent, against `$keys` (a run's events: its own key only).
     * Returns null when it is good, or the reason (for the log only; the caller answers one plain
     * 401 whatever it is). The nonce is remembered only after the signature checked out, so
     * unsigned noise cannot fill the cache.
     *
     * @param  list<string>  $keys
     */
    public static function verify(string $method, string $path, string $body, ?string $ts, ?string $nonce, ?string $sig, array $keys, ?int $now = null): ?string
    {
        if ($ts === null || $nonce === null || $sig === null || $ts === '' || $nonce === '' || $sig === '') {
            return 'missing signature headers';
        }
        if (preg_match('/^\d{9,11}$/', $ts) !== 1) {
            return 'bad timestamp';
        }
        $window = (int) config('ai.agent.replay_window_s', 60);
        if (abs(($now ?? time()) - (int) $ts) > $window) {
            return 'timestamp outside window';
        }
        if (preg_match(self::NONCE, $nonce) !== 1) {
            return 'bad nonce';
        }
        if (preg_match('/^v1=([0-9a-f]{64})$/', $sig, $m) !== 1) {
            return 'bad signature format';
        }
        $canonical = self::canonical($method, $path, $ts, $nonce, $body);
        $match = false;
        foreach ($keys as $key) {
            if ($key !== '' && hash_equals(hash_hmac('sha256', $canonical, $key), $m[1])) {
                $match = true;
            }
        }
        if (! $match) {
            return 'signature mismatch';
        }
        if (! Cache::add('ai:hmac-nonce:'.$nonce, 1, $window * 2 + 5)) {
            return 'nonce replayed';
        }

        return null;
    }

    /** Tests: forget the keys read from a file. */
    public static function flush(): void
    {
        self::$fileKeys = [];
    }
}
