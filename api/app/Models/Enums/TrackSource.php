<?php

namespace App\Models\Enums;

/** What a reduced route was drawn from. */
enum TrackSource: string
{
    use EnumValues;

    case Stream = 'stream';
    case Polyline = 'polyline';
}
