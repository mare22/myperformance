<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Domain\Ai\Access;
use App\Domain\Ai\Chat;
use App\Domain\Ai\Processing;
use App\Domain\Ai\Questions;
use App\Domain\Ai\RunTokens;
use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\ChatMessageStatus;
use App\Models\Enums\ChatRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one place a run ends, whoever ends it: mp-agent's result (the events callback), a refusal
 * before it started (RunStarter), a cancel, or mp:ai-sweep. Idempotent: a run that has ended is
 * left as it is. Ending a run:
 *
 * - sets its status, error kind, tokens and cost (what the monthly budget adds up);
 * - revokes its MCP token (the agent can no longer read or write anything);
 * - chat: stores the assistant message from the run's events (the answer's text and a compact
 *   line per tool call, in the order they happened), or what was there when it was cut off;
 * - processing: reads what became of the item (parsed | needs_input with the question | failed with
 *   the reason) and starts the user's next waiting processing run;
 * - closes the run's event stream with `done`, which carries the run and the stored message.
 */
final class RunFinisher
{
    /** A run that failed before or outside mp-agent's result. */
    public static function fail(AiJob $job, string $errorKind): void
    {
        self::finish($job, AiJobStatus::Failed, $errorKind, null);
    }

    public static function cancel(AiJob $job): void
    {
        self::finish($job, AiJobStatus::Cancelled, null, null);
    }

    /**
     * mp-agent's `result` event (agent/src/translate.mjs): {status: completed|failed|cancelled,
     * error_kind, usage, total_cost_usd, ...}.
     *
     * @param  array<string, mixed>  $result
     */
    public static function fromResult(AiJob $job, array $result): void
    {
        [$status, $kind] = match ($result['status'] ?? null) {
            'completed' => [AiJobStatus::Succeeded, null],
            'cancelled' => [AiJobStatus::Cancelled, null],
            default => [AiJobStatus::Failed, is_string($result['error_kind'] ?? null) ? $result['error_kind'] : 'internal'],
        };
        if ((int) ($result['refused_tool_calls'] ?? 0) > 0 || (int) ($result['permission_denials'] ?? 0) > 0) {
            // the model asked for a tool outside the app's MCP server and was refused: worth knowing
            Log::warning('AI run asked for a tool it may not use', ['run' => $job->getKey(), 'user' => $job->user_id,
                'refused_tool_calls' => (int) ($result['refused_tool_calls'] ?? 0), 'permission_denials' => (int) ($result['permission_denials'] ?? 0)]);
        }
        self::finish($job, $status, $kind, $result);
    }

    /** @param  array<string, mixed>|null  $result */
    public static function finish(AiJob $job, AiJobStatus $status, ?string $errorKind, ?array $result): void
    {
        $ended = DB::transaction(function () use ($job, $status, $errorKind, $result): ?AiJob {
            /** @var AiJob|null $row */
            $row = AiJob::query()->whereKey($job->getKey())->lockForUpdate()->first();
            if ($row === null || ! $row->isActive()) {
                return null;
            }
            if ($status === AiJobStatus::Succeeded && $row->cancel_requested_at !== null) {
                // the user's Stop crossed the worker's answer (the token was revoked at once, the
                // model ended its turn): the run was stopped, whatever the worker saw
                $status = AiJobStatus::Cancelled;
            }
            $row->status = $status;
            $row->finished_at = now();
            $row->error_kind = $status === AiJobStatus::Failed ? ($errorKind ?? 'internal') : null;
            $row->error = $row->error_kind === null ? null : (RunViews::ERRORS[$row->error_kind] ?? RunViews::ERRORS['internal']);
            $stored = is_array($row->result) ? $row->result : [];
            if ($result !== null) {
                $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
                $row->input_tokens = self::int($usage['input_tokens'] ?? null);
                $row->output_tokens = self::int($usage['output_tokens'] ?? null);
                $row->cache_read_tokens = self::int($usage['cache_read_input_tokens'] ?? null);
                $row->cache_write_tokens = self::int($usage['cache_creation_input_tokens'] ?? null);
                $cost = $result['total_cost_usd'] ?? null;
                $cost = is_int($cost) || is_float($cost) ? max(0.0, (float) $cost) : null;
                if (($result['usage_complete'] ?? true) === false && (int) ($result['model_calls'] ?? 1) > 0) {
                    // a call was cut off mid-answer (a Stop, a timeout): its tokens are floors and the
                    // CLI's cost leaves it out - priced here when the model's price is known, else
                    // the cost is unknown (never a zero), or the run's reservation for a budget
                    $stored['usage_partial'] = true;
                    $cut = is_array($result['interrupted_usage'] ?? null) ? $result['interrupted_usage'] : null;
                    $estimate = $cut === null ? null : Access::priceOf(is_string($cut['model'] ?? null) ? $cut['model'] : null, $cut);
                    if ($estimate !== null) {
                        $cost = round(($cost ?? 0.0) + $estimate, 6);
                        $stored['cost_basis'] = 'estimated';
                    } elseif (($reserved = Access::reservationOf($row)) !== null) {
                        $cost = max($cost ?? 0.0, $reserved);
                        $stored['cost_basis'] = 'reserved';
                    } elseif (! $cost) {
                        $cost = null;
                    }
                }
                $row->cost_usd = $cost;
                $stored = array_merge($stored, array_intersect_key($result, array_flip([
                    'status', 'stop_reason', 'subtype', 'terminal_reason', 'session_id', 'model', 'num_turns',
                    'duration_ms', 'duration_api_ms', 'tool_calls', 'refused_tool_calls', 'permission_denials', 'model_usage',
                    'interrupted_calls', 'model_calls',
                ])));
            } elseif ($row->dispatched_at !== null && ($reserved = Access::reservationOf($row)) !== null) {
                // the worker had the run and its result never came (lost, swept): what it may have
                // spent is unknown, so its budget reservation counts - never nothing
                $row->cost_usd = $reserved;
                $stored['cost_basis'] = 'reserved';
                $stored['usage_partial'] = true;
            }
            RunTokens::revoke($row);

            $text = is_string($result['text'] ?? null) ? $result['text'] : null;
            $message = null;
            $kind = RunViews::kindOf($row);
            if ($kind === 'test') {
                $events = RunEvents::all((int) $row->getKey());
                $reply = Chat::plainText(Chat::blocks($events, $text));
                $stored['reply'] = $reply === '' ? null : mb_substr($reply, 0, 200);
            } elseif ($row->chat_thread_id !== null) {
                $message = self::storeMessage($row, $text, is_string($result['model'] ?? null) ? $result['model'] : null);
            } elseif ($row->subject_id !== null) {
                $stored = array_merge($stored, Processing::outcome($row, $row->error_kind ?? ($status === AiJobStatus::Cancelled ? 'cancelled' : null)));
            }
            $row->result = $stored === [] ? null : $stored;
            $row->save();

            RunEvents::close((int) $row->getKey(), (int) $row->events_seq, [
                'run' => RunViews::run($row, $message?->getKey()),
                'message' => $message === null ? null : Chat::messageView($message),
            ]);

            return $row;
        });

        if ($ended !== null && $ended->subject_id !== null) {
            Processing::next((int) $ended->user_id);
        }
    }

    private static function storeMessage(AiJob $job, ?string $resultText, ?string $model): ?ChatMessage
    {
        /** @var ChatMessage|null $message */
        $message = ChatMessage::query()->where('ai_job_id', $job->getKey())->where('role', ChatRole::Assistant->value)->first();
        if ($message === null) {
            return null;
        }
        $events = RunEvents::all((int) $job->getKey());
        // a form the run asked with was written on the message while the run was going
        $message->content = [...Chat::blocks($events, $job->status === AiJobStatus::Succeeded ? $resultText : null),
            ...Questions::blocks((array) $message->content)];
        $message->status = match ($job->status) {
            AiJobStatus::Succeeded => ChatMessageStatus::Complete,
            AiJobStatus::Cancelled => ChatMessageStatus::Cancelled,
            default => ChatMessageStatus::Error,
        };
        $message->error = $job->error_kind;
        $message->model = $model ?? $job->model;
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost_usd'] as $k) {
            $message->setAttribute($k, $job->getAttribute($k));
        }
        $message->save();
        ChatThread::query()->whereKey($job->chat_thread_id)->update(['last_message_at' => now()]);

        return $message;
    }

    private static function int(mixed $v): ?int
    {
        return is_int($v) && $v >= 0 ? $v : (is_float($v) && $v >= 0 ? (int) $v : null);
    }
}
