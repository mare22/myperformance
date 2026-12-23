<?php

namespace App\Policies;

/** Race rows are their owner's alone (see OwnedPolicy). */
class RacePolicy extends OwnedPolicy {}
