<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\MacroMode;
use App\Models\Enums\TrainingCredit;
use Database\Factories\NutritionGoalFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The daily goal settings, versioned by valid_from. base_kcal is the user's own number and
 * outranks any estimate; null means "estimate it (Mifflin-St Jeor x activity_factor) and say so".
 * adjustment_kcal is the only deficit knob.
 */
class NutritionGoal extends Model
{
    /** @use HasFactory<NutritionGoalFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'activity_factor' => 1.4,
        'adjustment_kcal' => 0,
        'macro_mode' => 'g_per_kg',
        'training_credit' => 'same_day',
        'training_credit_pct' => 1.0,
        'net_of_resting' => true,
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'base_kcal' => 'integer',
            'activity_factor' => 'float',
            'adjustment_kcal' => 'integer',
            'macro_mode' => MacroMode::class,
            'protein_g_per_kg' => 'float',
            'fat_g_per_kg' => 'float',
            'protein_pct' => 'integer',
            'fat_pct' => 'integer',
            'carb_pct' => 'integer',
            'training_credit' => TrainingCredit::class,
            'training_credit_pct' => 'float',
            'net_of_resting' => 'boolean',
            'held_until' => 'date:Y-m-d',
        ];
    }

    /** The goal in force on a local date: the latest valid_from on or before it. */
    public function scopeValidOn(Builder $query, string $date): void
    {
        $query->where('valid_from', '<=', $date)->orderByDesc('valid_from')->limit(1);
    }
}
