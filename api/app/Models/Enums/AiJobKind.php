<?php

namespace App\Models\Enums;

/** What an AI job does. */
enum AiJobKind: string
{
    use EnumValues;

    case MealParse = 'meal_parse';
    case StrengthParse = 'strength_parse';
    case Chat = 'chat';
}
