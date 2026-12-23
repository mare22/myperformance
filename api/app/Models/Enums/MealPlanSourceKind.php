<?php

namespace App\Models\Enums;

/** Where a planned meal comes from. */
enum MealPlanSourceKind: string
{
    use EnumValues;

    case Cook = 'cook';
    case Staple = 'staple';
    case Recipe = 'recipe';
    case Out = 'out';
    case Free = 'free';
}
