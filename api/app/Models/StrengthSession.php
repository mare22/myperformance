<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\EntrySource;
use App\Models\Enums\ParseStatus;
use Database\Factories\StrengthSessionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A gym session as the user wrote it. The sentence is stored verbatim and a save derives nothing:
 * the session waits as pending until a parse writes its exercises and sets. One activity is one
 * session (a second one for the same activity is refused by the database).
 */
class StrengthSession extends Model
{
    /** @use HasFactory<StrengthSessionFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'pending',
        'source' => 'app',
        'corrected_by_athlete' => false,
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'status' => ParseStatus::class,
            'source' => EntrySource::class,
            'context' => 'array',
            'unresolved' => 'array',
            'corrected_by_athlete' => 'boolean',
            'parsed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Sessions that record a training: a sentence the user typed (any source but manual), or a
     * manual session with at least one set or a note. A manual session whose exercises were picked
     * and then left without a set is a training that did not happen: no week, list or count sees it.
     *
     * @param  Builder<StrengthSession>  $query
     */
    public function scopeRecorded(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('strength_sessions.source', '<>', EntrySource::Manual->value)
            ->orWhereRaw("coalesce(btrim(strength_sessions.note), '') <> ''")
            ->orWhereHas('sets'));
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /** @return HasMany<StrengthSessionExercise, $this> */
    public function exercises(): HasMany
    {
        return $this->hasMany(StrengthSessionExercise::class)->orderBy('position');
    }

    /** @return HasMany<StrengthSet, $this> */
    public function sets(): HasMany
    {
        return $this->hasMany(StrengthSet::class)->orderBy('position');
    }

    /** @return MorphMany<Photo, $this> */
    public function photos(): MorphMany
    {
        return $this->morphMany(Photo::class, 'photoable')->orderBy('position');
    }
}
