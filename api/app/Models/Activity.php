<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ActivitySource;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One activity, parsed from the raw Strava JSON at raw_path (the source of truth). sport_type is
 * Strava's, verbatim. Every measurement is nullable: Strava's 0.0 distance on a gym or treadmill
 * session is stored as null (the database refuses distance_m = 0).
 *
 * Soft-deleted when it disappears from Strava; derived rows stay until a hard delete.
 */
class Activity extends Model
{
    /** @use HasFactory<ActivityFactory> */
    use BelongsToUser, HasFactory, SoftDeletes;

    /** Sports on foot: the only ones where pace, GAP and decoupling are figures at all. */
    public const FOOT = ['Run', 'TrailRun', 'VirtualRun', 'Walk', 'Hike'];

    /** The "strength" alias. */
    public const GYM = ['WeightTraining', 'Workout', 'Crossfit', 'HighIntensityIntervalTraining', 'Yoga', 'Pilates'];

    /** Strava's workout_type for a race. */
    public const WORKOUT_RACE = 1;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'source' => 'strava',
    ];

    protected function casts(): array
    {
        return [
            'strava_id' => 'integer',
            'garmin_activity_id' => 'integer',
            'source' => ActivitySource::class,
            'workout_type' => 'integer',
            'start_utc' => 'datetime',
            'start_local' => 'datetime:Y-m-d\TH:i:s', // wall clock, no zone
            'local_date' => 'date:Y-m-d',
            'utc_offset_s' => 'integer',
            'distance_m' => 'float',
            'moving_time_s' => 'integer',
            'elapsed_time_s' => 'integer',
            'elevation_gain_m' => 'float',
            'elevation_loss_m' => 'float',
            'elev_high_m' => 'float',
            'elev_low_m' => 'float',
            'avg_speed_mps' => 'float',
            'max_speed_mps' => 'float',
            'avg_hr' => 'float',
            'max_hr' => 'float',
            'has_heartrate' => 'boolean',
            'avg_cadence' => 'float',
            'avg_watts' => 'float',
            'weighted_avg_watts' => 'float',
            'device_watts' => 'boolean',
            'kilojoules' => 'float',
            'calories' => 'float',
            'suffer_score' => 'float',
            'perceived_exertion' => 'float',
            'has_gps' => 'boolean',
            'trainer' => 'boolean',
            'commute' => 'boolean',
            'manual' => 'boolean',
            'is_private' => 'boolean',
            'upload_id' => 'integer',
            'pr_count' => 'integer',
            'achievement_count' => 'integer',
            'summary_synced_at' => 'datetime',
            'detail_synced_at' => 'datetime',
            'streams_synced_at' => 'datetime',
            'streams_available' => 'boolean',
            'derived_at' => 'datetime',
            'edited_distance_m' => 'float',
            'edited_elevation_gain_m' => 'float',
            'edited_at' => 'datetime',
        ];
    }

    /** @return HasOne<ActivityStream, $this> */
    public function stream(): HasOne
    {
        return $this->hasOne(ActivityStream::class);
    }

    /** @return HasMany<Lap, $this> */
    public function laps(): HasMany
    {
        return $this->hasMany(Lap::class)->orderBy('lap_index');
    }

    /** @return HasMany<Split, $this> */
    public function splits(): HasMany
    {
        return $this->hasMany(Split::class)->orderBy('split_index');
    }

    /** @return HasMany<BestEffort, $this> */
    public function bestEfforts(): HasMany
    {
        return $this->hasMany(BestEffort::class)->orderBy('effort_index');
    }

    /** @return HasOne<ActivityMetric, $this> */
    public function metrics(): HasOne
    {
        return $this->hasOne(ActivityMetric::class);
    }

    /** @return HasOne<SessionRpe, $this> */
    public function sessionRpe(): HasOne
    {
        return $this->hasOne(SessionRpe::class);
    }
}
