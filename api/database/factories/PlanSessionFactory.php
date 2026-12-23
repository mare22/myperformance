<?php

namespace Database\Factories;

use App\Models\PlanSession;
use App\Models\PlanWeek;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** An easy run on the week's first day; rest(), ceiling() and dash() give the other shapes. @extends Factory<PlanSession> */
class PlanSessionFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'plan_week_id' => $this->parentFor(PlanWeek::class),
            'user_id' => $this->userOf(PlanWeek::class, 'plan_week_id'),
            'training_plan_id' => $this->columnOf(PlanWeek::class, 'plan_week_id', 'training_plan_id'),
            'local_date' => $this->columnOf(PlanWeek::class, 'plan_week_id', 'start_date'),
            'seq' => $this->next() + 1,
            'sport_type' => 'Run',
            'title' => 'Easy run.',
            'prescription_md' => 'Easy run. Conversational.',
            'dose_text' => '10km',
            'distance_min_m' => 10000.0,
            'distance_max_m' => 10000.0,
            'load_planned' => 60.0,
            'labels' => [],
        ];
    }

    public function rest(): static
    {
        return $this->state(fn () => [
            'sport_type' => PlanSession::REST, 'is_rest' => true, 'title' => 'Rest.', 'prescription_md' => 'Rest.',
            'dose_text' => null, 'distance_min_m' => null, 'distance_max_m' => null, 'load_planned' => null,
        ]);
    }

    /** `<=8km`: an upper bound with no floor. */
    public function ceiling(): static
    {
        return $this->state(fn () => ['dose_text' => '<=8km', 'distance_min_m' => null, 'distance_max_m' => 8000.0, 'is_ceiling' => true]);
    }

    /** Load `-`: the author declined to cost it (null, not 0). */
    public function dash(): static
    {
        return $this->state(fn () => ['load_planned' => null, 'load_estimated' => false]);
    }
}
