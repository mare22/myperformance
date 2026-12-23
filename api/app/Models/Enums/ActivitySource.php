<?php

namespace App\Models\Enums;

/** Where an activity came from. */
enum ActivitySource: string
{
    use EnumValues;

    case Strava = 'strava';
    case Manual = 'manual';
    case Garmin = 'garmin';
}
