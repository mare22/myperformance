<?php

declare(strict_types=1);

namespace App\Domain\Import;

/**
 * A named, ordered set of importers (training, plans), so a module
 * registers its importers from its own namespace: config/import.php names the group class,
 * and a group whose class does not exist yet is simply not installed.
 */
interface ImporterGroup
{
    /**
     * The importers in the order they must run (a later one may rely on rows an earlier one
     * wrote, e.g. session RPE on activities).
     *
     * @return list<class-string<Importer>>
     */
    public function importers(): array;
}
