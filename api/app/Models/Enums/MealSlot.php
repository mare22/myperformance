<?php

namespace App\Models\Enums;

/** Which meal of the day the user says it was; never derived from the clock. */
enum MealSlot: string
{
    use EnumValues;

    case Dorucak = 'dorucak';
    case Rucak = 'rucak';
    case Uzina = 'uzina';
    case Vecera = 'vecera';
}
