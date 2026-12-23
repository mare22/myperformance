<?php

declare(strict_types=1);

namespace App\Domain\Import\Plans;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * training_plan/*.md of a snapshot folder -> training_plans, plan_weeks and plan_sessions: every
 * plan file through PlanFileRows (which says how a file becomes rows), named by its file stem.
 * README.md and TEMPLATE.md are not plans. Plans are never deleted by the import.
 */
final class TrainingPlanImporter implements Importer
{
    public const NAME = 'training-plans';

    private const SKIP = ['README.md', 'TEMPLATE.md'];

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);
        $files = array_values(array_filter(
            $context->files('training_plan', '*.md'),
            fn (string $path) => ! in_array(basename($path), self::SKIP, true),
        ));
        if ($files === []) {
            $report->warn('training_plan: no plan files in the snapshot');

            return $report;
        }

        DB::transaction(function () use ($user, $report, $files): void {
            $rows = new PlanFileRows($user);
            foreach ($files as $path) {
                $draft = $rows->read((string) file_get_contents($path), pathinfo($path, PATHINFO_FILENAME), basename($path));
                if ($draft === null) {
                    $report->skipped('training_plans', 1, 'a plan file with no readable start and end (frontmatter or weeks)');

                    continue;
                }
                $rows->write($draft, $report);
            }
        });

        return $report;
    }
}
