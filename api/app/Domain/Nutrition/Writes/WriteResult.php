<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use Illuminate\Http\JsonResponse;

/** A write's answer: its status (201 created, 200 replayed or changed) and its body. */
final class WriteResult
{
    /** @param array<string, mixed> $body */
    public function __construct(public readonly int $status, public readonly array $body) {}

    public function response(): JsonResponse
    {
        return response()->json($this->body, $this->status);
    }
}
