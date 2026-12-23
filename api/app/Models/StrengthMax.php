<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\StrengthSource;
use Database\Factories\StrengthMaxFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A max on file: a tested max (tested) or a logged single. Never an estimated 1RM - there is no
 * column for one, on purpose.
 */
class StrengthMax extends Model
{
    /** @use HasFactory<StrengthMaxFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'reps' => 1,
        'tested' => true,
        'source' => 'athlete',
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'weight_kg' => 'float',
            'reps' => 'integer',
            'tested' => 'boolean',
            'body_mass_kg' => 'float',
            'source' => StrengthSource::class,
            'version' => 'integer',
        ];
    }
}
