<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\MealPlanStapleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A fixed meal the plan repeats, with the exact sentence that gets logged when it is eaten. */
class MealPlanStaple extends Model
{
    /** @use HasFactory<MealPlanStapleFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'kcal' => 'integer',
            'kcal_min' => 'integer',
            'kcal_max' => 'integer',
            'kcal_estimate' => 'boolean',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<MealPlan, $this> */
    public function mealPlan(): BelongsTo
    {
        return $this->belongsTo(MealPlan::class);
    }
}
