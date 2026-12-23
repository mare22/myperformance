<?php

namespace App\Models\Enums;

/** What an import run read from (`import`: a snapshot folder run through ImportRunner). */
enum SyncSource: string
{
    use EnumValues;

    case Strava = 'strava';
    case Import = 'import';
    case Garmin = 'garmin';
}
