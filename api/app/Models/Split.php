<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\SplitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A per-kilometre split (Strava splits_metric). */
class Split extends Model
{
    /** @use HasFactory<SplitFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'split_index' => 'integer',
            'distance_m' => 'float',
            'elapsed_time_s' => 'integer',
            'moving_time_s' => 'integer',
            'elevation_difference_m' => 'float',
            'avg_speed_mps' => 'float',
            'avg_gap_speed_mps' => 'float',
            'avg_hr' => 'float',
            'pace_zone' => 'integer',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
