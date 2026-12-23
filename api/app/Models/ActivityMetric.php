<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\LoadSource;
use Database\Factories\ActivityMetricFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Metrics computed locally from an activity's streams (mp:derive); disposable. Pace-derived
 * figures (GAP speed and distance, NGP, decoupling, EF) exist on foot only (Sports::FOOT) and
 * are stored null for every other sport (ActivityMetrics::derive). What a screen blanks beyond
 * that (a gym day's distance and climb, a pool's span) is Figures::notApplicable().
 */
class ActivityMetric extends Model
{
    /** @use HasFactory<ActivityMetricFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'load_source' => 'none',
    ];

    protected function casts(): array
    {
        return [
            'gap_avg_speed_mps' => 'float',
            'gap_distance_m' => 'float',
            'ngp_speed_mps' => 'float',
            'normalized_grade_pct' => 'float',
            'decoupling_pct' => 'float',
            'efficiency_factor' => 'float',
            'hr_reserve_avg_pct' => 'float',
            'rtss' => 'float',
            'hrtss' => 'float',
            'trimp' => 'float',
            'intensity_factor' => 'float',
            'load' => 'float',
            'load_source' => LoadSource::class,
            'vam_m_per_h' => 'float',
            'elevation_gain_computed_m' => 'float',
            'elevation_loss_m' => 'float',
            'hr_sample_s' => 'float',
            'moving_sample_s' => 'float',
            'formula_version' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
