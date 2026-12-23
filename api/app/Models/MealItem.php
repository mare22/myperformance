<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\Confidence;
use App\Models\Enums\NutritionBasis;
use Database\Factories\MealItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One costed item of a meal: a food in grams or a recipe in servings. kcal and macros are frozen
 * at log time; a later change to the food or the recipe does not rewrite what was eaten.
 */
class MealItem extends Model
{
    /** @use HasFactory<MealItemFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'qty' => 'float',
            'grams' => 'float',
            'servings' => 'float',
            'kcal' => 'float',
            'protein_g' => 'float',
            'carb_g' => 'float',
            'fat_g' => 'float',
            'fiber_g' => 'float',
            'sugar_g' => 'float',
            'ethanol_g' => 'float',
            'basis' => NutritionBasis::class,
            'confidence' => Confidence::class,
            'energy_check' => 'array',
        ];
    }

    /** @return BelongsTo<Meal, $this> */
    public function meal(): BelongsTo
    {
        return $this->belongsTo(Meal::class);
    }

    /** @return BelongsTo<Food, $this> */
    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
