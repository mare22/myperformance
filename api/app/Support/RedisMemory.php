<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/**
 * How full a Redis instance is: INFO memory's used_memory against maxmemory (bytes; 0 = no limit).
 */
class RedisMemory
{
    /** @return array{used: int, max: int} */
    public function usage(string $connection): array
    {
        $info = Redis::connection($connection)->info('memory');

        // phpredis answers a flat array; some clients nest it under the section name.
        $memory = is_array($info['Memory'] ?? null) ? $info['Memory'] : $info;

        return [
            'used' => (int) ($memory['used_memory'] ?? 0),
            'max' => (int) ($memory['maxmemory'] ?? 0),
        ];
    }
}
