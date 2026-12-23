<?php

namespace App\Models\Enums;

/** A set's kind. */
enum SetKind: string
{
    use EnumValues;

    case Normal = 'normal';
    case Warmup = 'warmup';
    case Dropset = 'dropset';
    case Failure = 'failure';
}
