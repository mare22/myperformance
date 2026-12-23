<?php

namespace App\Models\Enums;

/** Who put an item on the shopping list. */
enum ShoppingSource: string
{
    use EnumValues;

    case Plan = 'plan';
    case Manual = 'manual';
}
