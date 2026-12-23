<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\SyncSource;
use App\Models\Enums\SyncStatus;
use Database\Factories\SyncRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** One import or sync run (Strava, Garmin, an import): what freshness reports. */
class SyncRun extends Model
{
    /** @use HasFactory<SyncRunFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'source' => SyncSource::class,
            'status' => SyncStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'counts' => 'array',
            'requests' => 'integer',
        ];
    }
}
