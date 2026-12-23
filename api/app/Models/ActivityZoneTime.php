<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ZoneModel;
use Database\Factories\ActivityZoneTimeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Seconds spent in one zone of one model (hr, pace, gap) during an activity. */
class ActivityZoneTime extends Model
{
    /** @use HasFactory<ActivityZoneTimeFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'model' => ZoneModel::class,
            'zone_index' => 'integer',
            'seconds' => 'float',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
