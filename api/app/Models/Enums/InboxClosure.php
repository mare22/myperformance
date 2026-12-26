<?php

namespace App\Models\Enums;

/** How the user closed a To log question. */
enum InboxClosure: string
{
    use EnumValues;

    case Saved = 'saved';
    case Skipped = 'skipped';
}
