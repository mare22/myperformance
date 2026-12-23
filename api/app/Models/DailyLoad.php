<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\DailyLoadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One calendar day of the load curve (derive fills the gaps). load is 0 on a day without
 * training; unloaded_count > 0 means some activity that day had no computable load, so the day's
 * load is a floor. The curve figures are null until enough history exists.
 */
class DailyLoad extends Model
{
    /** @use HasFactory<DailyLoadFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'load' => 'float',
            'activity_count' => 'integer',
            'unloaded_count' => 'integer',
            'ctl' => 'float',
            'atl' => 'float',
            'tsb' => 'float',
            'acwr' => 'float',
            'ramp_pct' => 'float',
            'monotony' => 'float',
            'strain' => 'float',
            'computed_at' => 'datetime',
        ];
    }
}
