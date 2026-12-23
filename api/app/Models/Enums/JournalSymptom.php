<?php

namespace App\Models\Enums;

/** What the athlete felt on a day of an illness; a row holds any number of them. */
enum JournalSymptom: string
{
    use EnumValues;

    case Fever = 'fever';
    case Throat = 'throat';
    case Nose = 'nose';
    case Cough = 'cough';
    case Stomach = 'stomach';
    case Fatigue = 'fatigue';
}
