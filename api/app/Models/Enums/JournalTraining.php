<?php

namespace App\Models\Enums;

/** What training was like on a day of an injury or an illness, in the athlete's own judgement. */
enum JournalTraining: string
{
    use EnumValues;

    case AsPlanned = 'as_planned';
    case FeltIt = 'felt_it';
    case Shortened = 'shortened';
    case CouldNot = 'could_not';
    case None = 'none';
}
