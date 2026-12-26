<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * An anticipated refusal of the AI API, rendered as
 * `{message, code, ...}` with its status: 422 `invalid` with `errors: {field: [code]}` for input,
 * 409 for state (`ai_not_configured`, `run_in_progress`, `not_processable`, `stale`, ...), 402
 * `budget_exceeded`, 429 `rate_limited` / `too_many_streams` with Retry-After. `message` is
 * English for logs and agents; screens translate `code`. Never carries a secret.
 */
final class AiError extends RuntimeException
{
    private const RULE_CODES = [
        'required' => 'required', 'required_without' => 'required', 'required_with' => 'required',
        'string' => 'text', 'integer' => 'integer',
        'numeric' => 'number', 'boolean' => 'boolean', 'array' => 'list', 'in' => 'invalid', 'min' => 'too_small',
        'max' => 'too_big', 'gte' => 'too_small', 'lte' => 'too_big', 'date_format' => 'date', 'regex' => 'invalid',
        'uuid' => 'uuid', 'prohibited' => 'not_allowed', 'list' => 'list', 'distinct' => 'duplicate',
    ];

    /** @param  array<string, mixed>  $extra */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** @param  array<string, mixed>  $extra */
    public static function conflict(string $code, string $message, array $extra = []): self
    {
        return new self(409, $code, $message, $extra);
    }

    /** @param  array<string, mixed>  $extra */
    public static function field(string $field, string $code, string $message, array $extra = []): self
    {
        return new self(422, 'invalid', $message, ['errors' => [$field => [$code]]] + $extra);
    }

    public static function throttled(string $code, string $message, int $retryAfter): self
    {
        return new self(429, $code, $message, ['retry_after' => $retryAfter], max(1, $retryAfter));
    }

    /**
     * Validate $data or throw a 422 whose messages are codes (never the value: a secret may be one).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules, self::RULE_CODES);
        if ($validator->fails()) {
            throw new self(422, 'invalid', 'The input is not valid.', ['errors' => $validator->errors()->toArray()]);
        }

        return $validator->validated();
    }

    public function render(): JsonResponse
    {
        $response = response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra, $this->status);
        if ($this->retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $this->retryAfter);
        }

        return $response;
    }

    /** Handled (true): these are answers, not faults, and nothing is logged for them. */
    public function report(): bool
    {
        return true;
    }
}
