<?php

namespace App\Models\Enums;

/** The backing values of a string enum, for validation rules and API metadata. */
trait EnumValues
{
    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
