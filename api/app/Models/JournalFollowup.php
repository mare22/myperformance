<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\JournalFollowupKind;
use App\Models\Enums\JournalTraining;
use Database\Factories\JournalFollowupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated row under an injury or an illness: a rating 0-10 (0 no pain or feeling fine, 10
 * worst), what training was like, symptoms, a note - or the record's closing or reopening.
 * Several rows a day are allowed, and every field is nullable: a day without a rated row is
 * unknown, never 0.
 */
class JournalFollowup extends Model
{
    /** @use HasFactory<JournalFollowupFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'kind' => 'log',
    ];

    protected function casts(): array
    {
        return [
            'journal_entry_id' => 'integer',
            'local_date' => 'date:Y-m-d',
            'kind' => JournalFollowupKind::class,
            'rating' => 'integer',
            'training' => JournalTraining::class,
            'symptoms' => 'array',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
