<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;

/**
 * A run's events as the browser follows them: one Redis stream per run (mp-redis, noeviction),
 * written by the events callback (and by Laravel itself for the closing `done`), read by the SSE
 * endpoint. Entry ids are not Redis' clock but the batch: `<seq>-<n>` for the n-th event of
 * mp-agent's batch `seq`, so a batch delivered twice lands on the same ids and is refused the
 * second time (XADD only takes a greater id) - the stream is idempotent by construction, and an
 * id is what the browser sends back as Last-Event-ID.
 *
 * Laravel's own last event of a run (`done`) takes `<last seq>-999999999`, after anything the
 * worker sent and before anything it could still send (refused: the run is over).
 *
 * Every stream expires (ttl_s from its first event, ttl_done_s once done): the database keeps the
 * run's result and the assistant message, the stream is only the live view.
 */
final class RunEvents
{
    public const DONE_INDEX = 999999999;

    public static function key(int $runId): string
    {
        return (string) config('ai.events.prefix', 'ai:run:').$runId;
    }

    private static function redis(): Connection
    {
        return Redis::connection();
    }

    /**
     * Append one batch's events at `<seq>-0`, `<seq>-1`, ... An id that is there already is
     * skipped (a redelivered batch). Returns how many were new.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public static function append(int $runId, int $seq, array $events, int $firstIndex = 0): int
    {
        $redis = self::redis();
        $key = self::key($runId);
        $added = 0;
        foreach (array_values($events) as $i => $event) {
            $id = $seq.'-'.($firstIndex + $i);
            $json = (string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($redis->xadd($key, $id, ['e' => $json], (int) config('ai.events.max_len', 20000), true) !== false) {
                $added++;
            }
        }
        if ($added > 0 && (int) $redis->ttl($key) < 0) {
            $redis->expire($key, (int) config('ai.events.ttl_s', 7200));
        }

        return $added;
    }

    /**
     * The closing event (`done`), after everything the worker sent. Idempotent.
     *
     * @param  array<string, mixed>  $event
     */
    public static function close(int $runId, int $lastSeq, array $event): void
    {
        $redis = self::redis();
        $key = self::key($runId);
        $json = (string) json_encode($event + ['type' => 'done'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $redis->xadd($key, $lastSeq.'-'.self::DONE_INDEX, ['e' => $json]);
        $redis->expire($key, (int) config('ai.events.ttl_done_s', 1800));
    }

    /**
     * Events after $afterId (exclusive; '0-0' = from the start), at most $count.
     *
     * @return list<array{id: string, event: array<string, mixed>}>
     */
    public static function after(int $runId, string $afterId, int $count = 500): array
    {
        $rows = self::redis()->xrange(self::key($runId), '('.$afterId, '+', $count);

        return self::decode(is_array($rows) ? $rows : []);
    }

    /**
     * Like after(), but waits up to $blockMs for something new when there is nothing yet.
     *
     * @return list<array{id: string, event: array<string, mixed>}>
     */
    public static function wait(int $runId, string $afterId, int $blockMs, int $count = 500): array
    {
        $now = self::after($runId, $afterId, $count);
        if ($now !== [] || $blockMs <= 0) {
            return $now;
        }
        $key = self::key($runId);
        $read = self::redis()->xread([$key => $afterId], $count, $blockMs);
        if (! is_array($read) || $read === []) {
            return [];
        }

        return self::decode((array) reset($read));
    }

    /**
     * Every event of a run so far (the finisher builds the stored message from them).
     *
     * @return list<array<string, mixed>>
     */
    public static function all(int $runId): array
    {
        $out = [];
        $after = '0-0';
        do {
            $page = self::after($runId, $after, 1000);
            foreach ($page as $row) {
                $out[] = $row['event'];
                $after = $row['id'];
            }
        } while (count($page) === 1000);

        return $out;
    }

    public static function forget(int $runId): void
    {
        self::redis()->del(self::key($runId));
    }

    /** A Last-Event-ID the browser sent back, or null when it is not one of ours. */
    public static function validId(?string $id): ?string
    {
        $id = $id === null ? '' : trim($id);

        return preg_match('/^\d{1,18}-\d{1,10}$/', $id) === 1 ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $rows
     * @return list<array{id: string, event: array<string, mixed>}>
     */
    private static function decode(array $rows): array
    {
        $out = [];
        foreach ($rows as $id => $fields) {
            $event = json_decode((string) ($fields['e'] ?? ''), true);
            if (is_array($event)) {
                $out[] = ['id' => (string) $id, 'event' => $event];
            }
        }

        return $out;
    }
}
