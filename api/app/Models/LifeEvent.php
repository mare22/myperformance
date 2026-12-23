<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\LifeEventKind;
use Database\Factories\LifeEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A date (or a range) in the athlete's life that the season shows beside the plan: a wedding, a
 * trip, a heavy work week. Never a training session and never part of a count; the plan is
 * guidance the athlete adjusts by feel, and these are what it is adjusted around.
 */
class LifeEvent extends Model
{
    /** @use HasFactory<LifeEventFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'kind' => 'event',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'kind' => LifeEventKind::class,
            'version' => 'integer',
        ];
    }

    /** The last day the event covers (the start for a one-day event). */
    public function lastDay(): string
    {
        return ($this->end_date ?? $this->local_date)->format('Y-m-d');
    }
}
