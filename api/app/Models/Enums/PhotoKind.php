<?php

namespace App\Models\Enums;

/** What a stored picture is of. */
enum PhotoKind: string
{
    use EnumValues;

    case Meal = 'meal';
    case Recipe = 'recipe';
    case FoodLabel = 'food_label';
    case Strength = 'strength';
}
