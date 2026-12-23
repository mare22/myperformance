<?php

namespace App\Models\Enums;

/** What a plan week is for. */
enum PlanWeekKind: string
{
    use EnumValues;

    case Build = 'build';
    case Deload = 'deload';
    case Peak = 'peak';
    case Taper = 'taper';
    case Race = 'race';
    case Recovery = 'recovery';
    case Ceiling = 'ceiling';
}
