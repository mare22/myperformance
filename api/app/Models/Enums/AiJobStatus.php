<?php

namespace App\Models\Enums;

/** An AI job's state. */
enum AiJobStatus: string
{
    use EnumValues;

    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
