<?php

namespace App\Policies;

/** StrengthSession rows are their owner's alone (see OwnedPolicy). */
class StrengthSessionPolicy extends OwnedPolicy {}
