<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\AthleteProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The athlete's body and physiological anchors, one row per user. Zones live in hr_zones and
 * pace_zones as explicit bounds; week_start and timezone live on users.
 */
class AthleteProfile extends Model
{
    /** @use HasFactory<AthleteProfileFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'pace_use_gap' => true,
        'about_version' => 0,
    ];

    protected function casts(): array
    {
        return [
            'birthdate' => 'date:Y-m-d',
            'birth_year' => 'integer',
            'height_cm' => 'float',
            'weight_kg' => 'float',
            'max_hr' => 'integer',
            'resting_hr' => 'integer',
            'lthr' => 'integer',
            'threshold_pace_s_per_km' => 'float',
            'pace_use_gap' => 'boolean',
            'about_version' => 'integer',
        ];
    }
}
