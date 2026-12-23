<?php

namespace App\Models\Enums;

/** Where a goal race stands. */
enum RaceStatus: string
{
    use EnumValues;

    case Planned = 'planned';
    case Done = 'done';
    case Dnf = 'dnf';
    case Dns = 'dns';
    case Cancelled = 'cancelled';
}
