<?php

namespace Database\Factories;

use App\Models\PlanWeek;
use App\Models\TrainingPlan;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/** @extends Factory<PlanWeek> */
class PlanWeekFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        $index = $this->next() + 1;

        return [
            'training_plan_id' => $this->parentFor(TrainingPlan::class),
            'user_id' => $this->userOf(TrainingPlan::class, 'training_plan_id'),
            'week_index' => $index,
            'start_date' => $this->columnOf(TrainingPlan::class, 'training_plan_id', 'start_date'),
            'end_date' => fn (array $a) => Carbon::parse($a['start_date'])->addDays(6)->toDateString(),
            'kind' => 'build',
            'load_target_min' => 220.0,
            'load_target_max' => 270.0,
            'purpose' => 'A synthetic purpose.',
        ];
    }
}
