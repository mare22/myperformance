<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImporterGroup;

/**
 * The training and wellness importers, in run order: activities first (streams,
 * the zone date, race results and session ratings all point at them).
 */
final class TrainingImporters implements ImporterGroup
{
    public function importers(): array
    {
        return [
            ActivityImporter::class,
            StreamImporter::class,
            ProfileImporter::class,
            RaceImporter::class,
            WellnessImporter::class,
        ];
    }
}
