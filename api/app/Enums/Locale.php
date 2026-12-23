<?php

namespace App\Enums;

/** The user's interface language. Serbian (Latin) is the default. */
enum Locale: string
{
    case Sr = 'sr';
    case En = 'en';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
