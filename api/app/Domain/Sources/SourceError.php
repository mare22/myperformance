<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An anticipated refusal of an activity source: a stable snake_case code the
 * screen translates, an HTTP status and an English message. Never carries a token, a key or a
 * response body. StravaError and GarminError are its kinds; a spent limit is the code
 * `rate_limited` with `window` and `resumes_at` in `extra`.
 */
class SourceError extends RuntimeException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage(), ...$this->extra], $this->status);
    }
}
