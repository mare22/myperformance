<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\SessionRpeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The debrief of one activity: Borg CR10 (0-10) and a sentence. sRPE load is rpe x minutes, which
 * is why it is per session and never merged into the day's check-in.
 */
class SessionRpe extends Model
{
    /** @use HasFactory<SessionRpeFactory> */
    use BelongsToUser, HasFactory;

    public const SCALE = 'cr10';

    protected $table = 'session_rpes';

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'rpe' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
