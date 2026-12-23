<?php

namespace App\Models\Enums;

/** How the macro goal is split. */
enum MacroMode: string
{
    use EnumValues;

    case GramsPerKg = 'g_per_kg';
    case Percent = 'percent';
}
