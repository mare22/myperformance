<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\MealPlanCookingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A pot: made on local_date, giving `servings` portions that keep fridge_days in the fridge. Every
 * portion is allocated to a day by an entry; one eaten past the fridge days must be frozen.
 */
class MealPlanCooking extends Model
{
    /** @use HasFactory<MealPlanCookingFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'servings' => 'float',
            'fridge_days' => 'integer',
            'labels' => 'array',
            'position' => 'integer',
        ];
    }

    /** The last day a portion keeps in the fridge, or null when the plan does not say. */
    public function fridgeUntil(): ?Carbon
    {
        return $this->fridge_days === null ? null : $this->local_date->copy()->addDays($this->fridge_days);
    }

    /** @return BelongsTo<MealPlan, $this> */
    public function mealPlan(): BelongsTo
    {
        return $this->belongsTo(MealPlan::class);
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return HasMany<MealPlanEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(MealPlanEntry::class);
    }
}
