<?php

declare(strict_types=1);

namespace App\Domain\Ai\Agent;

use RuntimeException;

/**
 * The key one run's events are signed with: mp-agent receives it in that
 * run's POST /runs (`callback_key`) and signs the run's batches to /internal/ai/runs/{id}/events
 * with it; the events route accepts nothing else. So the shared HMAC key (Laravel -> mp-agent,
 * which the worker and the smoke containers hold) cannot post a single event, and a key that
 * leaks out of one run covers that run only.
 *
 * Derived, not stored: HKDF-SHA256 of the application key (APP_KEY, which only mp-app and
 * mp-queue hold) with the run's id as context, so the same run always has the same key (a
 * re-sent POST /runs, a retried batch) and nothing secret sits in the database.
 */
final class RunCallbackKey
{
    public static function for(int $runId): string
    {
        if ($runId < 1) {
            throw new RuntimeException('A callback key needs a run id.');
        }

        return rtrim(strtr(base64_encode(hash_hkdf('sha256', self::root(), 32, 'mp-ai-callback-v1:'.$runId)), '+/', '-_'), '=');
    }

    private static function root(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }
        if (strlen($key) < 16) {
            throw new RuntimeException('No application key to derive a run\'s callback key from.');
        }

        return $key;
    }
}
