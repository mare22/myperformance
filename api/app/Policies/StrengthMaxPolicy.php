<?php

namespace App\Policies;

/** StrengthMax rows are their owner's alone (see OwnedPolicy). */
class StrengthMaxPolicy extends OwnedPolicy {}
