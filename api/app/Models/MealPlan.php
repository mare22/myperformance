<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\MealPlanStatus;
use Database\Factories\MealPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One week of planned eating (week_start honours the user's week_start). days holds the context
 * line per date; the prose stays Markdown in sections and is never parsed. A week with no plan
 * is the plain food log, never an error.
 */
class MealPlan extends Model
{
    /** @use HasFactory<MealPlanFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'week_start' => 'date:Y-m-d',
            'week_end' => 'date:Y-m-d',
            'status' => MealPlanStatus::class,
            'days' => 'array',
            'sections' => 'array',
            'parse_errors' => 'array',
            'parse_warnings' => 'array',
        ];
    }

    /** @return HasMany<MealPlanStaple, $this> */
    public function staples(): HasMany
    {
        return $this->hasMany(MealPlanStaple::class)->orderBy('position');
    }

    /** @return HasMany<MealPlanCooking, $this> */
    public function cookings(): HasMany
    {
        return $this->hasMany(MealPlanCooking::class)->orderBy('local_date')->orderBy('position');
    }

    /** @return HasMany<MealPlanEntry, $this> */
    public function entries(): HasMany
    {
        // slot keys sort alphabetically in the day's order: dorucak, rucak, uzina, vecera
        return $this->hasMany(MealPlanEntry::class)->orderBy('local_date')->orderBy('slot')->orderBy('n');
    }
}
