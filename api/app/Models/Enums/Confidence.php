<?php

namespace App\Models\Enums;

/** How much to trust one costed item. */
enum Confidence: string
{
    use EnumValues;

    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
}
