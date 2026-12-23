<?php

namespace App\Policies;

/** PlanProposal rows are their owner's alone (see OwnedPolicy). */
class PlanProposalPolicy extends OwnedPolicy {}
