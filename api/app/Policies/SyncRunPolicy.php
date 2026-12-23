<?php

namespace App\Policies;

/** SyncRun rows are their owner's alone (see OwnedPolicy). */
class SyncRunPolicy extends OwnedPolicy {}
