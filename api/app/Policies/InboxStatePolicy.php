<?php

namespace App\Policies;

/** InboxState rows are their owner's alone (see OwnedPolicy). */
class InboxStatePolicy extends OwnedPolicy {}
