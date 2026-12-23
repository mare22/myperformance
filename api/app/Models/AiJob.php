<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\AiJobKind;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\AiProvider;
use Database\Factories\AiJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One run of the user's AI: parse a meal or a gym session, answer in a chat, propose a plan.
 * subject is what it works on (a Meal, a StrengthSession, ...). Tokens and cost feed the monthly
 * budget of an API-key user.
 */
class AiJob extends Model
{
    /** @use HasFactory<AiJobFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'queued',
        'attempts' => 0,
        'events_seq' => 0,
    ];

    protected function casts(): array
    {
        return [
            'kind' => AiJobKind::class,
            'status' => AiJobStatus::class,
            'input' => 'array',
            'result' => 'array',
            'provider' => AiProvider::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'cost_usd' => 'decimal:6',
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'events_seq' => 'integer',
            'dispatched_at' => 'datetime',
            'last_event_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** queued or running: the run has not ended. */
    public function isActive(): bool
    {
        return in_array($this->status, [AiJobStatus::Queued, AiJobStatus::Running], true);
    }
}
