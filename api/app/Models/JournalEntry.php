<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\JournalEntryType;
use App\Models\Enums\JournalSide;
use Database\Factories\JournalEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The event log: an injury, an illness, a note or a weight, on a local date. An injury or an
 * illness is one record that stays open until it is resolved, with dated rows under it
 * (JournalFollowup).
 */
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
            'side' => JournalSide::class,
            'ask_after' => 'date:Y-m-d',
            'version' => 'integer',
        ];
    }

    /** @return HasMany<JournalFollowup, $this> */
    public function followups(): HasMany
    {
        return $this->hasMany(JournalFollowup::class);
    }

    /** An injury or an illness: the two kinds that are followed day by day. */
    public function isTracked(): bool
    {
        return in_array($this->type, [JournalEntryType::Injury, JournalEntryType::Illness], true);
    }
}
