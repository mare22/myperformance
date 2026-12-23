<?php

namespace App\Policies;

/** PlanWeek rows are their owner's alone (see OwnedPolicy). */
class PlanWeekPolicy extends OwnedPolicy {}
