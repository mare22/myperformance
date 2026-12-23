<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ParseStatus;
use Database\Factories\RecipeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A recipe is a template with no stock of servings. Energy per serving is exact; mass per serving
 * is unknown until cooked_g is set, so per-100 g exists only then. Items keep their line, and an
 * edit merges by line. version changes when the cost per serving does.
 */
class Recipe extends Model
{
    /** @use HasFactory<RecipeFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'pending',
        'version' => 1,
        'corrected_by_athlete' => false,
    ];

    protected function casts(): array
    {
        return [
            'servings' => 'float',
            'cooked_g' => 'float',
            'status' => ParseStatus::class,
            'version' => 'integer',
            'unresolved' => 'array',
            'parsed_at' => 'datetime',
            'corrected_by_athlete' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /** @return HasMany<RecipeItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RecipeItem::class)->orderBy('position');
    }

    /** @return MorphMany<Photo, $this> */
    public function photos(): MorphMany
    {
        return $this->morphMany(Photo::class, 'photoable')->orderBy('position');
    }
}
