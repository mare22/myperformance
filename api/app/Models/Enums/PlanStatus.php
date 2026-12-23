<?php

namespace App\Models\Enums;

/** A training plan's state. */
enum PlanStatus: string
{
    use EnumValues;

    case Draft = 'draft';
    case Upcoming = 'upcoming';
    case Active = 'active';
    case Archived = 'archived';
}
