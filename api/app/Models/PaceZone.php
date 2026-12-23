<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\PaceZoneFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One pace zone of a versioned set, in seconds per km: fast_s_per_km is the faster (smaller)
 * bound, slow_s_per_km the slower; null on either side means no limit there.
 */
class PaceZone extends Model
{
    /** @use HasFactory<PaceZoneFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'zone_index' => 'integer',
            'fast_s_per_km' => 'float',
            'slow_s_per_km' => 'float',
            'pct_threshold_speed_min' => 'float',
            'pct_threshold_speed_max' => 'float',
        ];
    }

    /** The set in force on a local date: the latest valid_from on or before it, per user. */
    public function scopeValidOn(Builder $query, string $date): void
    {
        $table = $this->getTable();

        $query->whereRaw(
            "{$table}.valid_from = (select max(z.valid_from) from {$table} z where z.user_id = {$table}.user_id and z.valid_from <= ?)",
            [$date],
        )->orderBy('zone_index');
    }
}
