<?php

namespace App\Policies;

/** PlanSession rows are their owner's alone (see OwnedPolicy). */
class PlanSessionPolicy extends OwnedPolicy {}
