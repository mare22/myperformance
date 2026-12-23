<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\MealPlanSourceKind;
use App\Models\Enums\MealSlot;
use Database\Factories\MealPlanEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One planned meal: which slot of which day eats what, from where (a cooking, a staple, a recipe,
 * eating out, or free words). entry_key `<date>:<slot>:<n>` is stable once a meal points at it.
 * kcal null is the author declining to cost it, not 0. skipped_at is the only stored mark: eaten
 * and swapped are a meal pointing here (meals.meal_plan_entry_id).
 */
class MealPlanEntry extends Model
{
    /** @use HasFactory<MealPlanEntryFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'n' => 1,
        'servings' => 1,
        'frozen' => false,
        'kcal_estimate' => false,
    ];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'slot' => MealSlot::class,
            'n' => 'integer',
            'source_kind' => MealPlanSourceKind::class,
            'kcal' => 'integer',
            'kcal_min' => 'integer',
            'kcal_max' => 'integer',
            'kcal_estimate' => 'boolean',
            'servings' => 'float',
            'frozen' => 'boolean',
            'drinks' => 'integer',
            'labels' => 'array',
            'skipped_at' => 'datetime',
        ];
    }

    public static function keyFor(string $date, MealSlot|string $slot, int $n): string
    {
        return sprintf('%s:%s:%d', $date, $slot instanceof MealSlot ? $slot->value : $slot, $n);
    }

    /** @return BelongsTo<MealPlan, $this> */
    public function mealPlan(): BelongsTo
    {
        return $this->belongsTo(MealPlan::class);
    }

    /** @return BelongsTo<MealPlanCooking, $this> */
    public function cooking(): BelongsTo
    {
        return $this->belongsTo(MealPlanCooking::class, 'meal_plan_cooking_id');
    }

    /** @return BelongsTo<MealPlanStaple, $this> */
    public function staple(): BelongsTo
    {
        return $this->belongsTo(MealPlanStaple::class, 'meal_plan_staple_id');
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return HasMany<Meal, $this> */
    public function meals(): HasMany
    {
        return $this->hasMany(Meal::class);
    }
}
