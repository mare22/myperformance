<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\PlanStatus;
use Database\Factories\TrainingPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A training block: weeks and sessions from the ```plan fences, everything else as prose sections
 * carried verbatim. Plan against actual is counts (done/moved/missed/skipped/pending/unknown),
 * never an adherence percentage.
 */
class TrainingPlan extends Model
{
    /** @use HasFactory<TrainingPlanFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'upcoming',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'status' => PlanStatus::class,
            'plan_format' => 'integer',
            'sections' => 'array',
            'parse_notes' => 'array',
        ];
    }

    /**
     * The plan's status on a day (the user's local date). The stored status is written once, when
     * the plan comes in, and nothing rewrites it as days pass: a stored draft or archived stays
     * what it is, and a stored upcoming or active is what the dates say on $today - upcoming
     * before the start, active from the start to the end, archived after it. Every reader asks
     * here, so Plan, Danas, Sezona and the coach agree on which plan is in force.
     */
    public function statusOn(string $today): PlanStatus
    {
        $stored = $this->status ?? PlanStatus::Upcoming;
        if ($stored === PlanStatus::Draft || $stored === PlanStatus::Archived) {
            return $stored;
        }

        return match (true) {
            $this->start_date->format('Y-m-d') > $today => PlanStatus::Upcoming,
            $this->end_date->format('Y-m-d') < $today => PlanStatus::Archived,
            default => PlanStatus::Active,
        };
    }

    /** @return BelongsTo<Race, $this> */
    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    /** @return HasMany<PlanWeek, $this> */
    public function weeks(): HasMany
    {
        return $this->hasMany(PlanWeek::class)->orderBy('week_index');
    }

    /** @return HasMany<PlanSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(PlanSession::class)->orderBy('local_date')->orderBy('seq');
    }

    /** @return HasMany<PlanProposal, $this> */
    public function proposals(): HasMany
    {
        return $this->hasMany(PlanProposal::class);
    }
}
