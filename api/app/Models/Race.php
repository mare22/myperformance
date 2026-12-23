<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\RaceFormat;
use App\Models\Enums\RacePriority;
use App\Models\Enums\RaceStatus;
use Database\Factories\RaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A goal race. A backyard race (format) has no predictable finish time, and every prediction
 * honours that. activity_id links the result once it is run.
 */
class Race extends Model
{
    /** @use HasFactory<RaceFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'planned',
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'format' => RaceFormat::class,
            'distance_m' => 'float',
            'elevation_gain_m' => 'float',
            'lap_distance_m' => 'float',
            'goal_laps' => 'integer',
            'goal_time_s' => 'integer',
            'priority' => RacePriority::class,
            'status' => RaceStatus::class,
            'strava_activity_id' => 'integer',
        ];
    }

    public function hasPredictableFinish(): bool
    {
        return $this->format === null;
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /** @return HasMany<TrainingPlan, $this> */
    public function trainingPlans(): HasMany
    {
        return $this->hasMany(TrainingPlan::class);
    }
}
