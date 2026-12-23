<?php

namespace App\Console\Commands;

use App\Support\RedisMemory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The alarm on Redis memory, run by the scheduler every five minutes (routes/console.php).
 *
 * mp-redis (queue, cache, rate limiters) never evicts: when it is full every cache write and
 * queue push fails and the app answers 500. mp-redis-sessions evicts the least recently used
 * sessions when full, so a full one means signed-in users are being logged out (remember-me
 * signs them in again). Either is worth a look long before it happens: a warning in the log at
 * WARN_RATIO, an error at CRITICAL_RATIO.
 */
class CheckRedisMemoryCommand extends Command
{
    public const WARN_RATIO = 0.75;

    public const CRITICAL_RATIO = 0.9;

    /** Redis connections (config/database.php) to watch. */
    public const CONNECTIONS = ['default', 'sessions'];

    protected $signature = 'mp:redis-memory';

    protected $description = 'Log a warning (75 %) or an error (90 %) when a Redis instance is filling up';

    public function handle(RedisMemory $memory): int
    {
        $status = self::SUCCESS;

        foreach (self::CONNECTIONS as $connection) {
            try {
                ['used' => $used, 'max' => $max] = $memory->usage($connection);
            } catch (Throwable $e) {
                Log::error("Redis memory: cannot read INFO from \"{$connection}\"", ['error' => $e->getMessage()]);
                $this->error("{$connection}: unreachable");
                $status = self::FAILURE;

                continue;
            }

            if ($max <= 0) {
                $this->line(sprintf('%s: %s used, no maxmemory', $connection, $this->mb($used)));

                continue;
            }

            $ratio = $used / $max;
            $line = sprintf('%s: %s of %s used (%d %%)', $connection, $this->mb($used), $this->mb($max), (int) round($ratio * 100));
            $context = ['connection' => $connection, 'used_memory' => $used, 'maxmemory' => $max];

            if ($ratio >= self::CRITICAL_RATIO) {
                Log::error('Redis memory critical: '.$line, $context);
                $this->error($line);
                $status = self::FAILURE;
            } elseif ($ratio >= self::WARN_RATIO) {
                Log::warning('Redis memory high: '.$line, $context);
                $this->warn($line);
            } else {
                $this->line($line);
            }
        }

        return $status;
    }

    private function mb(int $bytes): string
    {
        return sprintf('%.1f MB', $bytes / 1048576);
    }
}
