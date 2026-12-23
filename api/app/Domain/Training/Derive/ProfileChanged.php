<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use RuntimeException;

/**
 * A derive gave up on one activity: the profile in force changed during every attempt
 * (ActivityDeriver::ATTEMPTS). Nothing was stored and the activity is still marked for a new
 * derive.
 */
final class ProfileChanged extends RuntimeException {}
