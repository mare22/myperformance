<?php

namespace App\Policies;

/** ActivityTrack rows are their owner's alone (see OwnedPolicy). */
class ActivityTrackPolicy extends OwnedPolicy {}
