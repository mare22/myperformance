<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Domain\Ai\AiError;
use App\Domain\Ai\Chat;
use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\Enums\ChatRole;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/v1/ai/runs/{run}/stream: a run's events as server-sent events.
 *
 *   id: <seq>-<n>          the RunEvents id; the client sends the last one back as Last-Event-ID
 *   event: text_delta | tool_start | tool_end | error | done | reconnect
 *   data: {...}            JSON, one line
 *
 * The stream replays everything after Last-Event-ID (the header, or ?last_event_id= for a
 * client that cannot set headers), then follows the run live. It ends after `done` (the run's
 * last event: the run and, for a chat, the stored message), or after ai.sse.lifetime_s with
 * `reconnect` - php-fpm has few workers, so no stream holds one for long; the client reconnects
 * with the last id and loses nothing. A comment line every ai.sse.heartbeat_s keeps proxies
 * from closing an idle stream.
 *
 * The caps: at most ai.sse.per_user streams per user and ai.sse.global in all are open at once,
 * counted as requests, not as reusable slots. Every open stream is one entry (its own random id,
 * expiring) in a Redis sorted set of its user and in the global one; a Lua script drops expired
 * entries, counts and adds in one step, and one more stream is a 429 `too_many_streams` /
 * `streams_busy` with Retry-After. Only the stream itself removes its entry: in its `finally`,
 * which runs also when the browser goes away (a reload, another thread, a phone changing
 * networks) - the stream ignores the abort (ignore_user_abort), notices it at its next write (a
 * heartbeat at least every ai.sse.heartbeat_s) and returns, where PHP would otherwise end the
 * script at that write and skip it - and in a shutdown function (a fatal error, a killed
 * request). An entry whose worker died outright expires after the longest a stream can live.
 * Nothing ever removes another request's entry, so nothing a client sends can add a stream past
 * the caps.
 *
 * A tab that follows the same run again (a reload, a reconnect; the client sends its tab's id,
 * X-MP-Stream-Tab) need not wait for its old stream to notice the abort: the newest request of a
 * tab owns the tab's key, an older stream of that tab looks at the key every SUPERSEDE_CHECK_MS
 * and ends when it is no longer its own, and a request that finds the caps full while its tab has
 * a stream (or a request) before it waits up to ai.sse.handover_ms for that one's place. A newer
 * request of the same tab ends the wait (429). Another tab, with an id of its own, never ends
 * anything of this one.
 */
final class RunStream
{
    public const DONE = 'done';

    /** How often a stream with a tab looks whether a newer request of its tab replaced it (ms). */
    public const SUPERSEDE_CHECK_MS = 500;

    /** Between two tries of a request waiting for its tab's old stream to leave (ms). */
    private const HANDOVER_POLL_MS = 100;

    /** Admit one stream: 0 = admitted, 1 = the user's cap is full, 2 = the global cap is full. */
    private const ADMIT = <<<'LUA'
        local now = tonumber(ARGV[2])
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
        redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
        if redis.call('ZCARD', KEYS[1]) >= tonumber(ARGV[4]) then return 1 end
        if redis.call('ZCARD', KEYS[2]) >= tonumber(ARGV[5]) then return 2 end
        redis.call('ZADD', KEYS[1], ARGV[3], ARGV[1])
        redis.call('ZADD', KEYS[2], ARGV[3], ARGV[1])
        redis.call('PEXPIRE', KEYS[1], ARGV[6])
        redis.call('PEXPIRE', KEYS[2], ARGV[6])
        return 0
        LUA;

    /** The tab had a stream (or a waiting request) before this one: this one owns the tab now (1). */
    private const HANDOVER = <<<'LUA'
        if not redis.call('GET', KEYS[1]) then return 0 end
        redis.call('SET', KEYS[1], ARGV[1], 'PX', ARGV[2])
        return 1
        LUA;

    /** A stream leaves: its entries go, and the tab's key when it is still its own. */
    private const LEAVE = <<<'LUA'
        redis.call('ZREM', KEYS[1], ARGV[1])
        redis.call('ZREM', KEYS[2], ARGV[1])
        if KEYS[3] and redis.call('GET', KEYS[3]) == ARGV[1] then redis.call('DEL', KEYS[3]) end
        return 1
        LUA;

    /** Remove the tab's key when it is still this request's. */
    private const FORGET_TAB = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end
        return 0
        LUA;

    /** Did the browser go away? (tests replace it: the CLI never sees a client abort) */
    public static ?\Closure $aborted = null;

    /**
     * The pause between two tries of a request waiting for its tab's old stream to leave (tests
     * replace it: one process cannot run the old stream beside the new request).
     */
    public static ?\Closure $pause = null;

    public static function response(AiJob $job, ?string $lastEventId, ?string $tab = null): StreamedResponse
    {
        $after = RunEvents::validId($lastEventId) ?? '0-0';
        $runId = (int) $job->getKey();
        $tab = is_string($tab) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $tab) === 1 ? $tab : null;
        $keys = self::keys((int) $job->user_id, $runId, $tab);
        $owner = bin2hex(random_bytes(12));
        self::admit($keys, $owner);

        $left = false;
        $leave = static function () use ($keys, $owner, &$left): void {
            if ($left) {
                return;
            }
            $left = true;
            try {
                $tabKey = $keys['tab'];
                $tabKey === null
                    ? self::redis()->eval(self::LEAVE, 2, $keys['user'], $keys['all'], $owner)
                    : self::redis()->eval(self::LEAVE, 3, $keys['user'], $keys['all'], $tabKey, $owner);
            } catch (\Throwable) {
                // Redis gone: the entries expire by themselves
            }
        };
        // also when the response is never sent (an exception after this point, a fatal error)
        register_shutdown_function($leave);

        return new StreamedResponse(function () use ($runId, $after, $keys, $owner, $leave): void {
            // keep running when the client aborts, so the entries below are always removed
            ignore_user_abort(true);
            try {
                $tabKey = $keys['tab'];
                self::follow($runId, $after, $tabKey === null ? null : fn (): bool => self::redis()->get($tabKey) !== $owner);
            } finally {
                $leave();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, private',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /** How many streams are open now: the user's, or (null) all of them. */
    public static function open(?int $userId = null): int
    {
        $keys = self::keys($userId ?? 0, 0, null);

        return (int) self::redis()->zcount($userId === null ? $keys['all'] : $keys['user'], (string) self::nowMs(), '+inf');
    }

    /** @param  (\Closure(): bool)|null  $superseded  the tab followed this run again: end quietly */
    private static function follow(int $runId, string $after, ?\Closure $superseded = null): void
    {
        $lifetime = max(1, (int) config('ai.sse.lifetime_s', 55));
        $blockMs = max(0, (int) config('ai.sse.block_ms', 5000));
        if ($superseded !== null) {
            // a newer request of this tab may be waiting for this stream's place: look often
            $blockMs = min($blockMs, self::SUPERSEDE_CHECK_MS);
        }
        $heartbeat = max(1, (int) config('ai.sse.heartbeat_s', 15));
        if (PHP_SAPI !== 'cli') {
            // php-fpm's max_execution_time (60 s) counts from the request's start; a stream may
            // outlive it by a little. Never in the CLI (tests): it would bound the whole process.
            @set_time_limit($lifetime + 30);
        }
        $deadline = microtime(true) + $lifetime;
        $lastBeat = microtime(true);
        if (! self::send("retry: 3000\n\n")) {
            return;
        }

        while (true) {
            $left = (int) floor(($deadline - microtime(true)) * 1000);
            if ($left <= 0) {
                self::send("event: reconnect\ndata: {\"after\":".json_encode($after)."}\n\n");

                return;
            }
            $rows = RunEvents::wait($runId, $after, min($blockMs, $left));
            if ($superseded !== null && $superseded()) {
                // this tab follows the run on a newer request, which may be waiting for this place
                return;
            }
            foreach ($rows as $row) {
                $type = (string) ($row['event']['type'] ?? 'message');
                if (! self::send('id: '.$row['id']."\nevent: {$type}\ndata: ".json_encode($row['event'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n")) {
                    return;
                }
                $after = $row['id'];
                if ($type === self::DONE) {
                    return;
                }
            }
            if ($rows === []) {
                // the run ended but its stream has no `done` (expired, or Redis was emptied): say
                // how it ended from the database
                $job = AiJob::query()->find($runId);
                if ($job === null) {
                    return;
                }
                if (! $job->isActive() && RunEvents::after($runId, $after, 1) === []) {
                    $message = ChatMessage::query()->where('ai_job_id', $runId)->where('role', ChatRole::Assistant->value)->first();
                    $done = ['type' => self::DONE, 'run' => RunViews::run($job, $message?->getKey()),
                        'message' => $message === null ? null : Chat::messageView($message)];
                    self::send('id: '.((int) $job->events_seq).'-'.RunEvents::DONE_INDEX."\nevent: done\ndata: "
                        .json_encode($done, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n");

                    return;
                }
                if (microtime(true) - $lastBeat >= $heartbeat) {
                    // also how a browser that went away is noticed: the write fails
                    if (! self::send(": ping\n\n")) {
                        return;
                    }
                    $lastBeat = microtime(true);
                }
            }
        }
    }

    /** Write and flush one chunk; false when the browser has gone (the stream should end). */
    private static function send(string $chunk): bool
    {
        echo $chunk;
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();

        return ! (self::$aborted !== null ? (self::$aborted)() : connection_aborted() === 1);
    }

    /**
     * Count this request in, or refuse it (429). A request of a tab that had a stream before it
     * owns the tab's key from here on (the old stream ends within SUPERSEDE_CHECK_MS); when the
     * caps are full it waits up to ai.sse.handover_ms for a place instead of being refused at
     * once, and never takes one that is not free.
     *
     * @param  array{user: string, all: string, tab: ?string}  $keys
     */
    private static function admit(array $keys, string $owner): void
    {
        $redis = self::redis();
        $ttlMs = self::ttlMs();
        $refused = self::tryAdmit($redis, $keys, $owner, $ttlMs);
        $tabKey = $keys['tab'];
        if ($tabKey !== null) {
            if ($refused === 0) {
                // the newest request of the tab: an older stream of it ends at its next look
                $redis->psetex($tabKey, $ttlMs, $owner);
            } elseif ((int) $redis->eval(self::HANDOVER, 1, $tabKey, $owner, $ttlMs) === 1) {
                $until = microtime(true) + max(0, (int) config('ai.sse.handover_ms', 1500)) / 1000;
                while ($refused !== 0 && microtime(true) < $until) {
                    self::$pause !== null ? (self::$pause)() : usleep(self::HANDOVER_POLL_MS * 1000);
                    if ($redis->get($tabKey) !== $owner) {
                        // an even newer request of this tab: it waits now, this one gives up
                        break;
                    }
                    $refused = self::tryAdmit($redis, $keys, $owner, $ttlMs);
                }
                if ($refused !== 0) {
                    $redis->eval(self::FORGET_TAB, 1, $tabKey, $owner);
                }
            }
        }
        if ($refused === 1) {
            throw AiError::throttled('too_many_streams', 'This account already follows as many runs as it may at once.', 5);
        }
        if ($refused !== 0) {
            throw AiError::throttled('streams_busy', 'The server is following as many runs as it can; try again in a moment.', 5);
        }
    }

    /** @param  array{user: string, all: string, tab: ?string}  $keys */
    private static function tryAdmit(Connection $redis, array $keys, string $owner, int $ttlMs): int
    {
        $now = self::nowMs();

        return (int) $redis->eval(self::ADMIT, 2, $keys['user'], $keys['all'], $owner, $now, $now + $ttlMs,
            max(1, (int) config('ai.sse.per_user', 2)), max(1, (int) config('ai.sse.global', 4)), $ttlMs);
    }

    /**
     * How long an entry may stand for its stream: the longest a stream lives (its lifetime, one
     * more wait, a closing query) and a margin. Only a worker that died without its shutdown
     * leaves one standing that long.
     */
    private static function ttlMs(): int
    {
        return ((int) config('ai.sse.lifetime_s', 55) + (int) ceil((int) config('ai.sse.block_ms', 5000) / 1000) + 10) * 1000;
    }

    /** @return array{user: string, all: string, tab: ?string} */
    private static function keys(int $userId, int $runId, ?string $tab): array
    {
        $prefix = (string) config('ai.sse.prefix', 'ai:sse:');

        return [
            'user' => $prefix.'user:'.$userId,
            'all' => $prefix.'all',
            'tab' => $tab === null ? null : $prefix.'tab:'.$userId.':'.$runId.':'.$tab,
        ];
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private static function redis(): Connection
    {
        return Redis::connection();
    }
}
