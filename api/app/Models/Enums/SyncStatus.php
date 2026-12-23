<?php

namespace App\Models\Enums;

/** How an import run ended. */
enum SyncStatus: string
{
    use EnumValues;

    case Running = 'running';
    case Ok = 'ok';
    case Partial = 'partial';
    case Failed = 'failed';
}
