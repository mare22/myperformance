<?php

namespace App\Models\Enums;

/**
 * What a row under a journal entry is: what was written for a day, or one of the two events of
 * the record (it is over; it came back).
 */
enum JournalFollowupKind: string
{
    use EnumValues;

    case Log = 'log';
    case Closed = 'closed';
    case Reopened = 'reopened';

    /** Closing and reopening change the entry's state; a log never does. */
    public function isEvent(): bool
    {
        return $this !== self::Log;
    }
}
