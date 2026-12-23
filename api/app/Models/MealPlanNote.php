<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\MealPlanNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Context for the next meal plan. Kept after use: used_in_week names the plan that read it. */
class MealPlanNote extends Model
{
    /** @use HasFactory<MealPlanNoteFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'used_in_week' => 'date:Y-m-d',
        ];
    }
}
