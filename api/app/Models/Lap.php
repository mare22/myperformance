<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\LapFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A lap as the device recorded it. */
class Lap extends Model
{
    /** @use HasFactory<LapFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'lap_index' => 'integer',
            'strava_lap_id' => 'integer',
            'split' => 'integer',
            'start_local' => 'datetime:Y-m-d\TH:i:s', // wall clock, no zone
            'distance_m' => 'float',
            'elapsed_time_s' => 'integer',
            'moving_time_s' => 'integer',
            'avg_speed_mps' => 'float',
            'max_speed_mps' => 'float',
            'avg_hr' => 'float',
            'max_hr' => 'float',
            'avg_cadence' => 'float',
            'avg_watts' => 'float',
            'elevation_gain_m' => 'float',
            'start_index' => 'integer',
            'end_index' => 'integer',
            'pace_zone' => 'integer',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
