<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\Confidence;
use App\Models\Enums\NutritionBasis;
use Database\Factories\RecipeItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient line of a recipe, verbatim, with its cost once it is answered (null before). */
class RecipeItem extends Model
{
    /** @use HasFactory<RecipeItemFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'qty' => 'float',
            'grams' => 'float',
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

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return BelongsTo<Food, $this> */
    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }
}
