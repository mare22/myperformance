<?php

namespace App\Models\Enums;

/** The event log's kinds. */
enum JournalEntryType: string
{
    use EnumValues;

    case Injury = 'injury';
    case Illness = 'illness';
    case Note = 'note';
    case Weight = 'weight';
}
