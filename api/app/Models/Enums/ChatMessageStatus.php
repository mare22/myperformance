<?php

namespace App\Models\Enums;

/** A chat message's state while it streams. */
enum ChatMessageStatus: string
{
    use EnumValues;

    case Streaming = 'streaming';
    case Complete = 'complete';
    case Error = 'error';
    case Cancelled = 'cancelled';
}
