<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\HrZoneFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One heart-rate zone of a versioned set: rows sharing valid_from are one set. min_bpm is
 * inclusive, max_bpm exclusive, and null max_bpm means "and above".
 */
class HrZone extends Model
{
    /** @use HasFactory<HrZoneFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'zone_index' => 'integer',
            'min_bpm' => 'integer',
            'max_bpm' => 'integer',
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
