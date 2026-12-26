<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\EntrySource;
use App\Models\Enums\MealSlot;
use App\Models\Enums\ParseStatus;
use Database\Factories\MealFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One meal as the user wrote it. The sentence is the source of truth and is never edited; items
 * are derived and can be thrown away and recosted. A pending meal has no items (not zeros), so a
 * day with one is a floor, never a light day. slot is what the user chose, never derived from
 * time. A logged recipe serving is frozen (recipe_per_serving).
 */
class Meal extends Model
{
    /** @use HasFactory<MealFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'pending',
        'source' => 'app',
        'corrected_by_athlete' => false,
    ];

    /**
     * A meal deleted through the model lets its photos go rather than deleting them: unattached,
     * they stay a day (so "Restore" can put them back on the meal it writes again) and the sweep
     * deletes them after that (App\Domain\Photos\PhotoSweep, which also catches a meal deleted by
     * a query, where no event fires).
     */
    protected static function booted(): void
    {
        static::deleting(function (Meal $meal): void {
            Photo::query()->where('photoable_type', $meal->getMorphClass())->where('photoable_id', $meal->getKey())
                ->update(['photoable_type' => null, 'photoable_id' => null, 'position' => 0, 'updated_at' => now()]);
        });
    }

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'slot' => MealSlot::class,
            'status' => ParseStatus::class,
            'source' => EntrySource::class,
            'parsed_at' => 'datetime',
            'corrected_by_athlete' => 'boolean',
            'recipe_servings' => 'float',
            'recipe_version' => 'integer',
            'recipe_per_serving' => 'array',
            'plan_match' => 'boolean',
        ];
    }

    /** @return HasMany<MealItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(MealItem::class)->orderBy('position');
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return MorphMany<Photo, $this> */
    public function photos(): MorphMany
    {
        return $this->morphMany(Photo::class, 'photoable')->orderBy('position');
    }
}
