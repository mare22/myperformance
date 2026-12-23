<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\BestEffortFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Strava's best effort over a standard distance within one activity. Only detail-synced
 * activities have them, so bests and predictions are limited by activities.detail_synced_at.
 */
class BestEffort extends Model
{
    /** @use HasFactory<BestEffortFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'effort_index' => 'integer',
            'strava_effort_id' => 'integer',
            'distance_m' => 'float',
            'elapsed_time_s' => 'integer',
            'moving_time_s' => 'integer',
            'pr_rank' => 'integer',
            'start_index' => 'integer',
            'end_index' => 'integer',
            'start_local' => 'datetime:Y-m-d\TH:i:s', // wall clock, no zone
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
