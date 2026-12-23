<?php

namespace App\Policies;

/** JournalFollowup rows are their owner's alone (see OwnedPolicy). */
class JournalFollowupPolicy extends OwnedPolicy {}
