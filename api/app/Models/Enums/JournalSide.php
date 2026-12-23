<?php

namespace App\Models\Enums;

/** Which side of the body an injury is on. */
enum JournalSide: string
{
    use EnumValues;

    case Left = 'left';
    case Right = 'right';
    case Both = 'both';
}
