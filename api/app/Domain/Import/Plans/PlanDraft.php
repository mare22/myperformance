<?php

declare(strict_types=1);

namespace App\Domain\Import\Plans;

use App\Models\TrainingPlan;

/**
 * One plan text read into what its rows would be (PlanFileRows::read), before anything is
 * written: the plan's attributes, its weeks by week_index and each week's sessions.
 */
final class PlanDraft
{
    /**
     * @param  array<string, mixed>  $plan  the training_plans attributes
     * @param  array<int, array<string, mixed>>  $weeks  week_index => the plan_weeks attributes
     * @param  array<int, list<array<string, mixed>>>  $sessions  week_index => the plan_sessions attributes
     * @param  list<array{file: string, line: ?int, note: string}>  $notes  what the grammar could not read
     * @param  ?TrainingPlan  $existing  the plan on file this text is a new version of
     * @param  bool  $untitled  neither the frontmatter nor a `# ` heading names the plan
     * @param  bool  $raceMissing  goal_race names a race that is not on file (left unlinked)
     * @param  int  $activitiesMissing  strava: tags naming an activity that is not on file
     */
    public function __construct(
        public readonly array $plan,
        public readonly array $weeks,
        public readonly array $sessions,
        public readonly array $notes,
        public readonly ?TrainingPlan $existing,
        public readonly bool $untitled,
        public readonly bool $raceMissing,
        public readonly int $activitiesMissing,
    ) {}

    public function sessionCount(): int
    {
        return array_sum(array_map('count', $this->sessions));
    }
}
