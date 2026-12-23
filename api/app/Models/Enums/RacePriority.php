<?php

namespace App\Models\Enums;

/** How much a plan bends around a race. */
enum RacePriority: string
{
    use EnumValues;

    case A = 'A';
    case B = 'B';
    case C = 'C';
}
