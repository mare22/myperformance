<?php

namespace App\Policies;

/** A user's source connections (Strava, Garmin) are theirs alone (see OwnedPolicy). */
class SourceConnectionPolicy extends OwnedPolicy {}
