<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ExerciseMetric;
use App\Models\Enums\StrengthSource;
use Database\Factories\StrengthSessionExerciseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One line of a gym sentence (verbatim), resolved to a movement in the user's book, and its sets. */
class StrengthSessionExercise extends Model
{
    /** @use HasFactory<StrengthSessionExerciseFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'version' => 'integer',
            'metric' => ExerciseMetric::class,
            'basis' => StrengthSource::class,
        ];
    }

    /** @return BelongsTo<StrengthSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(StrengthSession::class, 'strength_session_id');
    }

    /** @return HasMany<StrengthSet, $this> */
    public function sets(): HasMany
    {
        return $this->hasMany(StrengthSet::class)->orderBy('set_index');
    }
}
