<?php

declare(strict_types=1);

namespace App\Domain\Push;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An anticipated refusal of the push feature: a stable code the screen translates, a status. */
final class PushError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
