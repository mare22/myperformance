<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\MealPlanWishFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dish wanted in the next plan: a recipe from the book or a sentence, costed on read (exact
 * recipe name match, never fuzzy). Kept after use: used_in_week names the plan that used it.
 */
class MealPlanWish extends Model
{
    /** @use HasFactory<MealPlanWishFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'servings' => 1,
    ];

    protected function casts(): array
    {
        return [
            'servings' => 'float',
            'used_in_week' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
