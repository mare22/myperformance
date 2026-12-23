<?php

namespace App\Models\Enums;

/** What kind of non-training date a life event is (the season shows them beside the plan). */
enum LifeEventKind: string
{
    use EnumValues;

    case Travel = 'travel';
    case Event = 'event';
    case Work = 'work';
    case Other = 'other';
}
