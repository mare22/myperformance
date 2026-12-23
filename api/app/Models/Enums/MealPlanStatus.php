<?php

namespace App\Models\Enums;

/** A meal plan's state. */
enum MealPlanStatus: string
{
    use EnumValues;

    case Active = 'active';
}
