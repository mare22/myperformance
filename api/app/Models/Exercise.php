<?php

namespace App\Models;

use App\Models\Enums\ExerciseMetric;
use Database\Factories\ExerciseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The global exercise catalogue (free-exercise-db, Unlicense), shared by every user and never
 * user-owned. Identity is the slug; names are English and name_sr is a display gloss that is never
 * resolved. A movement's pattern comes from the catalogue's own fields, never an invented taxonomy.
 */
class Exercise extends Model
{
    /** @use HasFactory<ExerciseFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $attributes = [
        'metric' => 'weight_reps',
        'aliases' => '[]',
        'primary_muscles' => '[]',
        'secondary_muscles' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'metric' => ExerciseMetric::class,
            'primary_muscles' => 'array',
            'secondary_muscles' => 'array',
            'instructions' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** @return HasMany<UserExercise, $this> */
    public function userExercises(): HasMany
    {
        return $this->hasMany(UserExercise::class);
    }
}
