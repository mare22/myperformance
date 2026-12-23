<?php

namespace App\Models\Enums;

/** Which formula produced an activity's load (none = no load could be computed). */
enum LoadSource: string
{
    use EnumValues;

    case None = 'none';
    case Hrtss = 'hrtss';
    case Rtss = 'rtss';
    case Duration = 'duration';
    case Srpe = 'srpe';
}
