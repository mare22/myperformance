<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Strava's two overlapping rate limits, as its response headers report them, shared by every
 * user's sync (they are the application's limits, not a user's).
 *
 * - X-RateLimit-Limit / -Usage: "15-minute,daily" for all requests; X-ReadRateLimit-Limit /
 *   -Usage the same for reads. Every request here is a read, so the smaller remainder of the two
 *   pairs is what is left.
 * - The 15-minute windows start at :00, :15, :30 and :45; the daily one at midnight UTC. A stored
 *   usage from an earlier window counts as reset (the next response corrects it).
 * - A response without the headers (the streams endpoint sends none and does not move the
 *   counters) makes the numbers stale: counted as `unmetered`, and the 429 handler is the real
 *   backstop there.
 * - A 429 blocks every sync until the window it names is over (`blocked_until`).
 *
 * Kept in the cache (Redis, noeviction) under one key; a lost key only means "unknown", which
 * asks Strava again.
 */
final class Budget
{
    public const KEY = 'strava:budget';

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $state = Cache::get(self::KEY);
        $state = is_array($state) ? $state : [];
        $now = CarbonImmutable::now('UTC');
        $defaults = [
            'short_limit' => 200, 'short_used' => 0, 'daily_limit' => 2000, 'daily_used' => 0,
            'read_short_limit' => null, 'read_short_used' => null, 'read_daily_limit' => null, 'read_daily_used' => null,
            'known' => false, 'unmetered' => 0, 'window' => null, 'day' => null, 'blocked_until' => null, 'blocked_window' => null,
        ];
        $state += $defaults;
        if ($state['window'] !== self::window($now)) {
            $state['short_used'] = 0;
            $state['read_short_used'] = $state['read_short_used'] === null ? null : 0;
        }
        if ($state['day'] !== $now->format('Y-m-d')) {
            $state['daily_used'] = 0;
            $state['read_daily_used'] = $state['read_daily_used'] === null ? null : 0;
        }
        if ($state['blocked_until'] !== null && CarbonImmutable::parse($state['blocked_until'])->lte($now)) {
            $state['blocked_until'] = null;
            $state['blocked_window'] = null;
        }

        return $state;
    }

    /** @param  array<string, string|list<string>|null>  $headers  response headers (any case) */
    public static function update(array $headers): void
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $pair = function (string $name) use ($headers): ?array {
            $raw = $headers[strtolower($name)] ?? null;
            $raw = is_array($raw) ? ($raw[0] ?? null) : $raw;
            if (! is_string($raw) || $raw === '') {
                return null;
            }
            $parts = array_map('trim', explode(',', $raw));
            if (count($parts) < 2 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
                return null;
            }

            return [(int) $parts[0], (int) $parts[1]];
        };

        $state = self::state();
        $now = CarbonImmutable::now('UTC');
        $limits = $pair('X-RateLimit-Limit');
        $usage = $pair('X-RateLimit-Usage');
        $readLimits = $pair('X-ReadRateLimit-Limit');
        $readUsage = $pair('X-ReadRateLimit-Usage');
        if ($limits !== null) {
            [$state['short_limit'], $state['daily_limit']] = $limits;
        }
        if ($usage !== null) {
            [$state['short_used'], $state['daily_used']] = $usage;
        }
        if ($readLimits !== null) {
            [$state['read_short_limit'], $state['read_daily_limit']] = $readLimits;
        }
        if ($readUsage !== null) {
            [$state['read_short_used'], $state['read_daily_used']] = $readUsage;
        }
        if ($limits !== null || $usage !== null) {
            $state['known'] = true;
            $state['unmetered'] = 0;
            $state['window'] = self::window($now);
            $state['day'] = $now->format('Y-m-d');
        } else {
            $state['unmetered']++;
        }
        self::save($state);
    }

    public static function shortRemaining(?array $state = null): int
    {
        $s = $state ?? self::state();
        $left = [(int) $s['short_limit'] - (int) $s['short_used']];
        if ($s['read_short_limit'] !== null && $s['read_short_used'] !== null) {
            $left[] = (int) $s['read_short_limit'] - (int) $s['read_short_used'];
        }

        return min($left);
    }

    public static function dailyRemaining(?array $state = null): int
    {
        $s = $state ?? self::state();
        $left = [(int) $s['daily_limit'] - (int) $s['daily_used']];
        if ($s['read_daily_limit'] !== null && $s['read_daily_used'] !== null) {
            $left[] = (int) $s['read_daily_limit'] - (int) $s['read_daily_used'];
        }

        return min($left);
    }

    /**
     * Before every request: refuse when a 429 window is still open, or when either budget is
     * within its safety margin. Never sleeps (a queued job stops and the scheduler resumes it).
     *
     * @throws RateLimited
     */
    public static function preflight(): void
    {
        $state = self::state();
        if ($state['blocked_until'] !== null) {
            throw new RateLimited((string) ($state['blocked_window'] ?? 'short'), CarbonImmutable::parse($state['blocked_until']),
                'Strava answered 429; waiting for its window to reset.');
        }
        if (! $state['known']) {
            return;
        }
        if (self::dailyRemaining($state) <= (int) config('strava.daily_safety')) {
            throw new RateLimited('daily', self::nextUtcMidnight(), 'The daily Strava budget is spent.');
        }
        if (self::shortRemaining($state) <= (int) config('strava.short_safety')) {
            throw new RateLimited('short', self::nextQuarter(), 'The 15-minute Strava budget is spent.');
        }
    }

    /**
     * Strava answered 429: block until the window that is spent resets (the daily one when the
     * headers say the day is gone, else the next quarter hour).
     */
    public static function exhausted(array $headers): RateLimited
    {
        self::update($headers);
        $state = self::state();
        $daily = $state['known'] && self::dailyRemaining($state) <= 0;
        $until = $daily ? self::nextUtcMidnight() : self::nextQuarter();
        $state['blocked_until'] = $until->toIso8601String();
        $state['blocked_window'] = $daily ? 'daily' : 'short';
        self::save($state);

        return new RateLimited($daily ? 'daily' : 'short', $until, 'Strava answered 429.');
    }

    /** @return array<string, mixed> what the sync and the status read (no secrets in it) */
    public static function snapshot(): array
    {
        $s = self::state();

        return [
            'known' => (bool) $s['known'],
            'short' => ['used' => $s['short_used'], 'limit' => $s['short_limit'], 'read_used' => $s['read_short_used'], 'read_limit' => $s['read_short_limit']],
            'daily' => ['used' => $s['daily_used'], 'limit' => $s['daily_limit'], 'read_used' => $s['read_daily_used'], 'read_limit' => $s['read_daily_limit']],
            'short_remaining' => $s['known'] ? self::shortRemaining($s) : null,
            'daily_remaining' => $s['known'] ? self::dailyRemaining($s) : null,
            'unmetered' => (int) $s['unmetered'],
            'blocked_until' => $s['blocked_until'],
        ];
    }

    public static function nextQuarter(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now('UTC');
        $minute = intdiv((int) $now->minute, 15) * 15 + 15;

        return $now->startOfHour()->addMinutes($minute)->addSecond();
    }

    public static function nextUtcMidnight(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->startOfDay()->addDay()->addSeconds(5);
    }

    private static function window(CarbonImmutable $now): string
    {
        return $now->format('Y-m-d H:').str_pad((string) (intdiv((int) $now->minute, 15) * 15), 2, '0', STR_PAD_LEFT);
    }

    /** @param  array<string, mixed>  $state */
    private static function save(array $state): void
    {
        Cache::put(self::KEY, $state, now()->addDays(2));
    }
}
