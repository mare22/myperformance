<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * An anticipated refusal of a strength write, rendered as JSON: `{message, code, ...}` with the
 * status. 422 for input (`code: "invalid"` plus `errors: {field: [code]}`, every message an
 * i18n-able code, never English prose), 409 for state (`stale` with the row as it is now,
 * `activity_taken`, `not_manual`, `sentence_locked`). `message`
 * is English for logs and agents; screens translate `code`.
 */
final class StrengthError extends RuntimeException
{
    /** Laravel's rule names -> the codes the API sends (the same word, or a plainer one). */
    private const RULE_CODES = [
        'required' => 'required', 'required_without' => 'required', 'required_without_all' => 'required',
        'integer' => 'integer', 'numeric' => 'number', 'string' => 'text', 'boolean' => 'boolean',
        'array' => 'list', 'list' => 'list', 'uuid' => 'uuid', 'date_format' => 'date', 'date' => 'date',
        'min' => 'too_small', 'max' => 'too_big', 'gt' => 'positive', 'gte' => 'too_small', 'lte' => 'too_big',
        'between' => 'out_of_range', 'in' => 'invalid', 'distinct' => 'duplicate', 'prohibited' => 'not_allowed',
        'prohibits' => 'not_allowed', 'regex' => 'invalid', 'present' => 'required', 'nullable' => 'invalid',
    ];

    /** @param  array<string, mixed>  $extra */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    /** @param  array<string, mixed>  $extra */
    public static function conflict(string $code, string $message, array $extra = []): self
    {
        return new self(409, $code, $message, $extra);
    }

    /** One field refused with one code. */
    public static function field(string $field, string $code, string $message, array $extra = []): self
    {
        return new self(422, 'invalid', $message, ['errors' => [$field => [$code]]] + $extra);
    }

    /**
     * The same refusal with its fields named from the root of the body it came in: a field of one
     * item of a list is `exercises.2.name`, not `name`.
     */
    public function under(string $path): self
    {
        $errors = [];
        foreach ($this->extra['errors'] ?? [] as $field => $codes) {
            $errors["{$path}.{$field}"] = $codes;
        }

        return new self($this->status, $this->errorCode, $this->getMessage(), ($errors === [] ? [] : ['errors' => $errors]) + $this->extra);
    }

    /**
     * Validate $data or throw a 422 whose messages are codes.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed> the validated keys only
     */
    public static function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules, self::RULE_CODES);
        if ($validator->fails()) {
            throw new self(422, 'invalid', 'The input is not valid.', ['errors' => $validator->errors()->toArray()]);
        }

        return self::inOrder($validator->validated());
    }

    /**
     * Lists in the order they were sent. The validator collects its answer rule by rule, so an
     * item that has no value for the first rule would come after one that has: a set of seconds
     * after a set of repetitions, whichever was done first.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function inOrder(array $data): array
    {
        if (array_filter(array_keys($data), is_string(...)) === []) {
            ksort($data);
        }

        return array_map(fn ($value) => is_array($value) ? self::inOrder($value) : $value, $data);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra, $this->status);
    }
}
