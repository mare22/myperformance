<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\SetKind;
use Database\Factories\StrengthSetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One set. reps, weight_kg, seconds and distance_m are all nullable: a bodyweight or banded set is
 * weight_kg null, never 0 (the database refuses 0). Kilograms never feed a load curve.
 * per_side: one set done on each side in turn ("2 x" before a one-leg movement); reps are per side
 * and weight_kg is the total of both hands.
 */
class StrengthSet extends Model
{
    /** @use HasFactory<StrengthSetFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'kind' => 'normal',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'set_index' => 'integer',
            'kind' => SetKind::class,
            'reps' => 'integer',
            'weight_kg' => 'float',
            'seconds' => 'float',
            'distance_m' => 'float',
            'rpe' => 'float',
            'per_side' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<StrengthSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(StrengthSession::class, 'strength_session_id');
    }
}
