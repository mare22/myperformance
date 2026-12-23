<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\SkipReason;
use Database\Factories\PlanSessionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of a ```plan fence: date (or span), sport, dose, load, tags and the prescription
 * verbatim. A dose is fixed (min = max), a band (min < max) or a ceiling (is_ceiling, no min: a
 * ceiling row never reads "under"). load_planned null is a dash - declined to cost it - not 0.
 */
class PlanSession extends Model
{
    /** @use HasFactory<PlanSessionFactory> */
    use BelongsToUser, HasFactory;

    public const REST = 'Rest';

    /** Days late a session may still turn up before it is missed; key sessions get 0. */
    public const DEFAULT_FLEX_DAYS = 2;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'seq' => 1,
        'is_rest' => false,
        'is_ceiling' => false,
        'load_estimated' => false,
        'is_key' => false,
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'seq' => 'integer',
            'is_rest' => 'boolean',
            'distance_min_m' => 'float',
            'distance_max_m' => 'float',
            'duration_min_s' => 'integer',
            'duration_max_s' => 'integer',
            'is_ceiling' => 'boolean',
            'load_planned' => 'float',
            'load_estimated' => 'boolean',
            'is_key' => 'boolean',
            'flex_days' => 'integer',
            'strava_activity_id' => 'integer',
            'skip_reason' => SkipReason::class,
            'labels' => 'array',
            'line' => 'integer',
            'version' => 'integer',
            'planned_date' => 'date:Y-m-d',
            'edited_at' => 'datetime',
        ];
    }

    /** flex_days as written, else 0 for a key session and the default for the rest. */
    public function effectiveFlexDays(): int
    {
        return $this->flex_days ?? ($this->is_key ? 0 : self::DEFAULT_FLEX_DAYS);
    }

    /** @return BelongsTo<TrainingPlan, $this> */
    public function trainingPlan(): BelongsTo
    {
        return $this->belongsTo(TrainingPlan::class);
    }

    /** @return BelongsTo<PlanWeek, $this> */
    public function week(): BelongsTo
    {
        return $this->belongsTo(PlanWeek::class, 'plan_week_id');
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
