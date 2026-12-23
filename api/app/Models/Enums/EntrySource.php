<?php

namespace App\Models\Enums;

/** Who wrote a meal or gym sentence (`import`: brought in by an import, provenance only). */
enum EntrySource: string
{
    use EnumValues;

    case App = 'app';
    case Ai = 'ai';
    case Manual = 'manual';
    case Import = 'import';
}
