<?php

namespace App\Models\Enums;

/** A race format that changes how a finish is predicted (null = a normal race). */
enum RaceFormat: string
{
    use EnumValues;

    case Backyard = 'backyard';
}
