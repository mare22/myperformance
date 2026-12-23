<?php

namespace Database\Factories;

use App\Models\PlanProposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PlanProposal> */
class PlanProposalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'training_plan',
            'summary' => 'Move the long run to Sunday.',
            'payload' => ['operations' => [['op' => 'move', 'session' => 1, 'to' => '2026-01-04']]],
            'status' => 'pending',
        ];
    }
}
