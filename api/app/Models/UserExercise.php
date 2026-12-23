<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ExerciseMetric;
use App\Models\Enums\StrengthSource;
use Database\Factories\UserExerciseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A movement in the user's exercise book: their name and aliases for it, linked to the catalogue
 * (exercise_id) or a movement of their own (exercise_id null, muscles set here). Resolution is
 * exact match on key or aliases; two candidates means neither.
 */
class UserExercise extends Model
{
    /** @use HasFactory<UserExerciseFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'metric' => 'weight_reps',
        'source' => 'athlete',
        'aliases' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'metric' => ExerciseMetric::class,
            'primary_muscles' => 'array',
            'secondary_muscles' => 'array',
            'source' => StrengthSource::class,
            'version' => 'integer',
        ];
    }
}
