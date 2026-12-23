<?php

namespace App\Policies;

/** WellnessCheckin rows are their owner's alone (see OwnedPolicy). */
class WellnessCheckinPolicy extends OwnedPolicy {}
