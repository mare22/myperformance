<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Models\AiJob;
use App\Models\Scopes\UserScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * mp-agent's events for one run (POST /internal/ai/runs/{id}/events, after the HMAC and the
 * peer check in the controller). Body: {run_id, seq, events, done}.
 *
 * - Idempotent by seq: a batch at or below the run's events_seq was stored already and is
 *   answered 200 again (the worker retries a batch whose answer it lost). The run's row is
 *   locked while a batch is stored, so two deliveries of one batch never both land.
 * - A run that has ended (cancelled, swept, failed) answers 410: the worker stops it.
 * - Events are projected to what a browser may see (RunEvents): text, tool calls with a short
 *   argument summary, notices. Usage and the result stay on the server; the result ends the run
 *   (RunFinisher), whose `done` event carries the stored message.
 *
 * Returns [HTTP status, body].
 */
final class RunIntake
{
    /** What the browser sees of each event type (anything else is dropped). */
    private const VISIBLE = [
        'text_delta' => ['text', 'message_id'],
        'tool_start' => ['id', 'tool', 'name', 'allowed', 'args'],
        'tool_end' => ['id', 'tool', 'ok', 'error', 'ms'],
        'error' => ['kind', 'final', 'message', 'message_id'],
    ];

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function accept(int $runId, array $body): array
    {
        $seq = $body['seq'] ?? null;
        $events = $body['events'] ?? null;
        if ((string) ($body['run_id'] ?? '') !== (string) $runId || ! is_int($seq) || $seq < 1 || ! is_array($events) || ! array_is_list($events)) {
            return [422, ['error' => 'invalid_batch']];
        }
        $userId = AiJob::acrossUsers()->whereKey($runId)->value('user_id');
        if ($userId === null) {
            return [404, ['error' => 'unknown_run']];
        }

        return UserScope::actingAs((int) $userId, fn () => DB::transaction(function () use ($runId, $seq, $events): array {
            /** @var AiJob|null $job */
            $job = AiJob::query()->whereKey($runId)->lockForUpdate()->first();
            if ($job === null) {
                return [404, ['error' => 'unknown_run']];
            }
            if ($seq <= (int) $job->events_seq) {
                return [200, ['stored' => 0, 'duplicate' => true]];
            }
            if (! $job->isActive()) {
                return [410, ['error' => 'run_ended', 'status' => $job->status->value]];
            }
            if ($seq !== (int) $job->events_seq + 1) {
                Log::warning('AI run events skipped a batch', ['run' => $runId, 'expected' => (int) $job->events_seq + 1, 'got' => $seq]);
            }
            $visible = [];
            $result = null;
            foreach ($events as $event) {
                if (! is_array($event) || ! is_string($event['type'] ?? null)) {
                    continue;
                }
                $type = $event['type'];
                if ($type === 'result') {
                    $result = $event;

                    continue;
                }
                if (isset(self::VISIBLE[$type])) {
                    $visible[] = ['type' => $type] + array_intersect_key($event, array_flip(self::VISIBLE[$type]));
                }
            }
            $stored = RunEvents::append($runId, $seq, $visible);
            $job->events_seq = $seq;
            $job->last_event_at = now();
            $job->save();
            if ($result !== null) {
                RunFinisher::fromResult($job, $result);
            }

            return [200, ['stored' => $stored, 'duplicate' => false, 'ended' => $result !== null]];
        }));
    }
}
