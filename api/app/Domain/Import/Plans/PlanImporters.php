<?php

declare(strict_types=1);

namespace App\Domain\Import\Plans;

use App\Domain\Import\ImporterGroup;

/**
 * Training plans: after training (a plan points at its goal race, and a session's strava: tag at
 * an activity).
 */
final class PlanImporters implements ImporterGroup
{
    public function importers(): array
    {
        return [TrainingPlanImporter::class];
    }
}
