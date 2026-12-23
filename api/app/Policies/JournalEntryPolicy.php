<?php

namespace App\Policies;

/** JournalEntry rows are their owner's alone (see OwnedPolicy). */
class JournalEntryPolicy extends OwnedPolicy {}
