<?php

namespace App\Models\Enums;

/** A sentence (meal, recipe, gym session): written, structured, or stopped on a question only the user can answer. */
enum ParseStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Parsed = 'parsed';
    case NeedsInput = 'needs_input';
}
