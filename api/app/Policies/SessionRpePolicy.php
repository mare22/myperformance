<?php

namespace App\Policies;

/** SessionRpe rows are their owner's alone (see OwnedPolicy). */
class SessionRpePolicy extends OwnedPolicy {}
