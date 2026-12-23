<?php

namespace App\Actions\Users;

use Illuminate\Support\Str;

/**
 * A generated password (the temporary one of mp:user-reset-password, a throwaway account's): 24
 * letters and digits (about 140 bits), no symbols, so it survives being typed on a phone. It goes
 * to a file once and only its hash is stored.
 */
class GenerateTemporaryPassword
{
    public const LENGTH = 24;

    public function __invoke(): string
    {
        return Str::password(self::LENGTH, letters: true, numbers: true, symbols: false, spaces: false);
    }
}
