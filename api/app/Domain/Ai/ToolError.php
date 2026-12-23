<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use RuntimeException;

/**
 * An anticipated refusal of an MCP tool: answered to the model as a tool error (`isError: true`)
 * with `code: message`, never a stack trace. The message is English, written for the model: it says
 * what was wrong and what to do instead.
 */
final class ToolError extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    /** @param  array<string, mixed>  $details */
    public static function of(string $code, string $message, array $details = []): self
    {
        return new self($code, $message, $details);
    }

    /** The text the model reads. */
    public function toText(): string
    {
        $text = "{$this->errorCode}: {$this->getMessage()}";
        if ($this->details !== []) {
            $text .= "\n".json_encode($this->details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $text;
    }
}
