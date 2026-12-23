<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\PlanWeekKind;
use Database\Factories\PlanWeekFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One week of a plan: its kind, load target band, the > purpose line and its prose. */
class PlanWeek extends Model
{
    /** @use HasFactory<PlanWeekFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'week_index' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'kind' => PlanWeekKind::class,
            'load_target_min' => 'float',
            'load_target_max' => 'float',
        ];
    }

    /** @return BelongsTo<TrainingPlan, $this> */
    public function trainingPlan(): BelongsTo
    {
        return $this->belongsTo(TrainingPlan::class);
    }

    /** @return HasMany<PlanSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(PlanSession::class)->orderBy('local_date')->orderBy('seq');
    }
}
