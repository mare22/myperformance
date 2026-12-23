<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\AiRunTokenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One AI run's bearer token for the MCP server (/mcp). Only the SHA-256 of the token is stored;
 * the plain token exists in the job that minted it and in the agent process of that one run.
 * Minted and revoked by App\Domain\Ai\RunTokens, checked by App\Http\Middleware\AuthenticateMcpRun.
 */
class AiRunToken extends Model
{
    /** @use HasFactory<AiRunTokenFactory> */
    use BelongsToUser, HasFactory;

    public const SCOPE_CHAT = 'chat';

    public const SCOPE_OBRADI_MEAL = 'obradi_meal';

    public const SCOPE_OBRADI_STRENGTH = 'obradi_strength';

    public const SCOPES = [self::SCOPE_CHAT, self::SCOPE_OBRADI_MEAL, self::SCOPE_OBRADI_STRENGTH];

    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['token_hash'];

    protected $attributes = [
        'tool_calls' => 0,
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'tool_calls' => 'integer',
            'meal_id' => 'integer',
            'strength_session_id' => 'integer',
            'ai_job_id' => 'integer',
        ];
    }

    /** @return BelongsTo<AiJob, $this> */
    public function aiJob(): BelongsTo
    {
        return $this->belongsTo(AiJob::class);
    }

    /** @return BelongsTo<Meal, $this> */
    public function meal(): BelongsTo
    {
        return $this->belongsTo(Meal::class);
    }
}
