<?php

namespace App\Models\Enums;

/** How training energy is credited to the daily goal. */
enum TrainingCredit: string
{
    use EnumValues;

    case SameDay = 'same_day';
    case Trailing7 = 'trailing_7';
    case None = 'none';
}
