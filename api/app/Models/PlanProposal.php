<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ProposalKind;
use App\Models\Enums\ProposalStatus;
use Database\Factories\PlanProposalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A change the AI proposes to a training or meal plan. Nothing changes until the user accepts it;
 * payload is the proposed change in a shape the plan writer applies.
 */
class PlanProposal extends Model
{
    /** @use HasFactory<PlanProposalFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ProposalKind::class,
            'payload' => 'array',
            'status' => ProposalStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
