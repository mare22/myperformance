<?php

namespace App\Models\Enums;

/** Why a planned session was skipped. */
enum SkipReason: string
{
    use EnumValues;

    case Travel = 'travel';
    case Illness = 'illness';
    case Injury = 'injury';
    case Work = 'work';
    case Choice = 'choice';
    case Weather = 'weather';
    case Other = 'other';
}
