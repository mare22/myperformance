<?php

namespace App\Console\Commands;

use App\Domain\Plans\Writes\PlanImport;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * A training plan file into an account, from the terminal: the same check and the same write as
 * the Plan screen's import (App\Domain\Plans\Writes\PlanImport).
 *
 *   mp:plan-import {email} {path}             save the plan (a new one, or the same plan updated)
 *   mp:plan-import {email} {path} --dry-run   check only, write nothing
 *
 * Prints what the plan is in numbers (its id, dates, status, weeks, sessions), what was written
 * and every note with its line and code - never the file's own words (a title, a prescription, a
 * value as written). Exit code 0 when the plan was saved (or, on a dry run, could be); 1 when it
 * was refused, the account does not exist or the file cannot be read.
 */
class PlanImportCommand extends Command
{
    protected $signature = 'mp:plan-import
        {email : the account that gets the plan}
        {path : a plan file in the plan-file format (a path this process can read)}
        {--dry-run : check the file and write nothing}';

    protected $description = 'Bring a training plan file into an account (check it with --dry-run)';

    public function handle(): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->error('No such user.');

            return self::FAILURE;
        }
        $path = (string) $this->argument('path');
        // no more is read than tells a text over the limit apart: one cut there is refused for
        // its length before anything looks at its characters (CRLF line ends count double)
        $text = is_file($path) ? @file_get_contents($path, false, null, 0, 2 * PlanImport::MAX_BYTES + 1) : false;
        if ($text === false) {
            $this->error('The plan file cannot be read.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $answer = UserScope::actingAs($user, fn () => PlanImport::run($user, $text, $dryRun));

        if ($answer['plan'] !== null) {
            $this->describe($answer);
        }
        $this->notes($answer);

        if ($answer['refused'] !== null) {
            $this->error($answer['refused'] === 'errors'
                ? 'Not saved: the plan has errors.'
                : "Not saved: the file was refused ({$answer['refused']}).");

            return self::FAILURE;
        }
        $this->info(match (true) {
            $dryRun => 'Checked: the plan can be saved. Nothing was written.',
            $answer['replaces'] === null => "Saved: plan {$answer['plan']['id']} is new.",
            default => "Saved: plan {$answer['plan']['id']} was updated in place.",
        });

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $answer */
    private function describe(array $answer): void
    {
        $plan = $answer['plan'];
        $this->line(sprintf('%s..%s, %s: %d week(s), %d session(s), %d rest day(s)%s',
            $plan['start_date'], $plan['end_date'], $plan['status'], $plan['weeks'], $plan['sessions'], $plan['rest_days'],
            $plan['goal_race'] === null ? '' : ", goal race {$plan['goal_race']['id']} on {$plan['goal_race']['date']}"));
        if (($old = $answer['replaces']) !== null) {
            $this->line(sprintf('A new version of plan %d (%s..%s): %d session(s) on file, %d changed by hand that the file replaces.',
                $old['id'], $old['start_date'], $old['end_date'], $old['sessions'], $old['hand_edited']));
        }
        foreach ($answer['overlaps'] as $other) {
            $this->line(sprintf('Overlaps plan %d (%s..%s, %s); both stay.', $other['id'], $other['start_date'], $other['end_date'], $other['status']));
        }
        if (($shown = $answer['shown']) !== null) {
            $this->line('Plan and Danas show today: '.($shown['this'] ? 'this plan.' : "plan {$shown['id']}."));
        }
        foreach ($answer['written'] ?? [] as $table => $kinds) {
            $this->line(sprintf('%s: %d created, %d updated, %d unchanged, %d deleted',
                $table, $kinds['created'] ?? 0, $kinds['updated'] ?? 0, $kinds['unchanged'] ?? 0, $kinds['deleted'] ?? 0));
        }
    }

    /** @param array<string, mixed> $answer */
    private function notes(array $answer): void
    {
        if ($answer['notes'] === []) {
            return;
        }
        $this->line(sprintf('Notes: %d error(s), %d warning(s)', $answer['counts']['errors'], $answer['counts']['warnings']));
        foreach ($answer['notes'] as $note) {
            $this->line(sprintf('  %-7s %-9s %s: %s', $note['level'], $note['line'] === null ? 'plan' : 'line '.$note['line'], $note['code'], $note['note']));
        }
    }
}
