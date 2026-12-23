<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\TrackSource;
use Database\Factories\ActivityTrackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The route reduced once by derive, never on a read: `track` is real coordinates for the map
 * (a route starts at home - it is served only to its owner), `shape` a normalised 0..1000 drawing
 * for cards. Not serialized by default: an API resource opts in to the track explicitly.
 */
class ActivityTrack extends Model
{
    /** @use HasFactory<ActivityTrackFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['track', 'bounds'];

    protected function casts(): array
    {
        return [
            'source' => TrackSource::class,
            'track' => 'array',
            'points' => 'integer',
            'bounds' => 'array',
            'shape' => 'array',
            'shape_points' => 'integer',
            'shape_breaks' => 'array',
            'shape_aspect' => 'float',
            'span_m' => 'float',
            'computed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
