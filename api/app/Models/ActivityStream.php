<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\ActivityStreamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Where an activity's raw streams are (a .json.gz in the raw store) and what they hold. */
class ActivityStream extends Model
{
    /** @use HasFactory<ActivityStreamFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'keys' => 'array',
            'sample_count' => 'integer',
            'is_empty' => 'boolean',
            'bytes' => 'integer',
            'fetched_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }
}
