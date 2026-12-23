<?php

namespace App\Policies;

/** TrainingPlan rows are their owner's alone (see OwnedPolicy). */
class TrainingPlanPolicy extends OwnedPolicy {}
