<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiRunToken;
use InvalidArgumentException;

/**
 * The committed system prompts (api/resources/ai/*.md), one per run scope:
 * the coach chat, processing a meal, processing a gym session. The job that builds a run takes the
 * prompt for its scope and appends what is per run (today's date, the account language); nothing
 * personal is ever written into these files.
 */
final class Prompts
{
    public const FILES = [
        AiRunToken::SCOPE_CHAT => 'coach.md',
        AiRunToken::SCOPE_MEAL_PARSE => 'meal-parse.md',
        AiRunToken::SCOPE_STRENGTH_PARSE => 'strength-parse.md',
    ];

    /** The system prompt of a run scope (chat | meal_parse | strength_parse). */
    public static function system(string $scope): string
    {
        $file = self::FILES[$scope] ?? throw new InvalidArgumentException("No prompt for the scope [{$scope}].");

        return (string) file_get_contents(resource_path('ai/'.$file));
    }
}
