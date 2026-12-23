<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Models\User;

/**
 * One part of an import (ImportRunner): reads its files from a snapshot folder and upserts one
 * user's rows. Registered in config/import.php (directly, or through an ImporterGroup).
 *
 * Contract every importer keeps:
 * - Idempotent: a second run over the same files writes nothing and reports "unchanged".
 * - Incremental: only what changed in the snapshot is written (checksums, natural keys).
 * - Runs inside UserScope::actingAs($user): owned queries see this user's rows and new rows get
 *   their user_id from the context. Shared catalogue rows (foods) must be given null on purpose.
 * - Never puts the user's own values (food names, notes, health text) into a warning: counts and
 *   field names only.
 */
interface Importer
{
    /** Short unique name, used by ImportRunner::resolve() and in the report (e.g. "activities"). */
    public function name(): string;

    public function import(User $user, ImportContext $context): ImportReport;
}
