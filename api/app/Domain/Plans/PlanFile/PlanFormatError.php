<?php

namespace App\Domain\Plans\PlanFile;

use InvalidArgumentException;

/** A fence that cannot be read at all, as opposed to one bad row (planfile.PlanFormatError). */
final class PlanFormatError extends InvalidArgumentException {}
