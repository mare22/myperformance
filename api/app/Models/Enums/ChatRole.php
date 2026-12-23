<?php

namespace App\Models\Enums;

/** Who a chat message is from. */
enum ChatRole: string
{
    use EnumValues;

    case User = 'user';
    case Assistant = 'assistant';
}
