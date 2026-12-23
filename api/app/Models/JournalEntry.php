<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\JournalEntryType;
use Database\Factories\JournalEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** The event log: an injury, an illness, a note or a weight, on a local date. */
class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'resolved' => false,
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'type' => JournalEntryType::class,
            'severity' => 'integer',
            'value' => 'float',
            'resolved' => 'boolean',
            'resolved_on' => 'date:Y-m-d',
            'affects_running' => 'boolean',
            'version' => 'integer',
        ];
    }
}
