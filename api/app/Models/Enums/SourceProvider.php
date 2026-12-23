<?php

namespace App\Models\Enums;

/** Where a user's activities come from: one of these at a time. */
enum SourceProvider: string
{
    use EnumValues;

    case Strava = 'strava';
    case Garmin = 'garmin';
}
