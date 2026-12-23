<?php

namespace App\Models\Enums;

/** Which stream a zone time was computed on. */
enum ZoneModel: string
{
    use EnumValues;

    case Hr = 'hr';
    case Pace = 'pace';
    case Gap = 'gap';
}
