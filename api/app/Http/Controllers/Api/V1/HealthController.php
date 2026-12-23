<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * GET /api/v1/health: is the app up, and can it reach its database and Redis (both instances:
 * queue and cache, and sessions; "redis" is true only when both answer).
 * Public and cheap; it says true/false per dependency, never why (the reason goes to the log).
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $db = $this->check('db', fn () => DB::select('select 1') !== []);
        $redis = $this->check('redis', fn () => (bool) Redis::connection()->ping())
            && $this->check('redis-sessions', fn () => (bool) Redis::connection('sessions')->ping());

        $ok = $db && $redis;

        return response()->json([
            'ok' => $ok,
            'app' => true,
            'db' => $db,
            'redis' => $redis,
        ], $ok ? 200 : 503);
    }

    /**
     * @param  callable(): bool  $probe
     */
    private function check(string $name, callable $probe): bool
    {
        try {
            return $probe();
        } catch (Throwable $e) {
            Log::warning("health: {$name} unreachable", ['error' => $e->getMessage()]);

            return false;
        }
    }
}
