<?php

namespace App\Policies;

/** AthleteProfile rows are their owner's alone (see OwnedPolicy). */
class AthleteProfilePolicy extends OwnedPolicy {}
