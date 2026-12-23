<?php

namespace App\Console\Commands;

use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\Deriver;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Recomputes one user's derived training data from the raw store: per activity the metrics
 * (load, rTSS/hrTSS/TRIMP, GAP, decoupling, EF, descent, ...), time in zone and the route track,
 * then the whole daily load curve to today in the user's time zone. Never downloads anything.
 *
 *   php artisan mp:derive 1                   activities missing an output (the default)
 *   php artisan mp:derive 1 --all             every activity (after editing zones or anchors)
 *   php artisan mp:derive 1 --activity=12,34  these activities (our ids or Strava ids)
 *   php artisan mp:derive 1 --all --queue     the same work as a queued batch (Horizon)
 *
 * Output is counts only, never the user's values.
 */
class DeriveCommand extends Command
{
    protected $signature = 'mp:derive
        {user : The user\'s id or email}
        {--all : Recompute every activity}
        {--activity= : Only these activities: comma-separated ids or Strava ids}
        {--only-missing : Only activities missing an output or derived by an older formula (the default)}
        {--queue : Dispatch one job per activity and a final daily-load job instead of running here}
        {--json : Print the result as JSON}';

    protected $description = 'Derive activity metrics, zone time, tracks and the daily load from the raw store';

    public function handle(Deriver $deriver): int
    {
        $value = (string) $this->argument('user');
        $user = ctype_digit($value) ? User::query()->find((int) $value) : User::query()->where('email', $value)->first();
        if ($user === null) {
            $this->error('No such user.');

            return self::FAILURE;
        }
        if ($this->option('all') && $this->option('only-missing')) {
            $this->error('--all and --only-missing exclude each other.');

            return self::FAILURE;
        }

        $only = null;
        if (($list = $this->option('activity')) !== null && $list !== '') {
            $resolved = $deriver->resolve($user, explode(',', (string) $list));
            if ($resolved['unknown'] !== []) {
                $this->error(count($resolved['unknown']).' activity id(s) not found for this user.');

                return self::FAILURE;
            }
            $only = $resolved['found'];
        }
        // Named activities are recomputed unless --only-missing says otherwise.
        $mode = $this->option('only-missing') || (! $this->option('all') && $only === null)
            ? Deriver::MISSING : Deriver::ALL;
        $ids = $deriver->select($user, $mode, $only);
        $json = (bool) $this->option('json');

        if ($this->option('queue')) {
            $queued = DeriveQueue::dispatch($user, $ids);
            $result = ['user_id' => $user->getKey(), 'mode' => $mode, 'queued' => true, 'activities' => count($ids)] + $queued;
            // `jobs` counts what was really queued: an activity whose job still waits is not queued again
            $new = $ids === [] ? 0 : max(0, $queued['jobs'] - 1);
            $json ? $this->line((string) json_encode($result, JSON_PRETTY_PRINT))
                : $this->info(sprintf('Queued %d of %d activit%s for user %d; the daily load follows them.', $new, count($ids), count($ids) === 1 ? 'y' : 'ies', $user->getKey()));

            return self::SUCCESS;
        }

        $bar = null;
        if (! $json && count($ids) > 0) {
            $bar = $this->output->createProgressBar(count($ids));
        }
        $counts = $deriver->run($user, $ids, $bar === null ? null : fn () => $bar->advance());
        $bar?->finish();
        if ($bar !== null) {
            $this->newLine();
        }

        if ($json) {
            $this->line((string) json_encode(['user_id' => $user->getKey(), 'mode' => $mode] + $counts, JSON_PRETTY_PRINT));
        } else {
            $this->table(['activities', 'with streams', 'with HR zones', 'with track', 'failed', 'daily loads', 'seconds'], [[
                $counts['activities'], $counts['with_streams'], $counts['with_hr_zones'], $counts['with_track'],
                $counts['failed'], $counts['daily_loads'], $counts['seconds'],
            ]]);
            foreach ($counts['failures'] as $failure) {
                $this->warn("activity {$failure['activity_id']}: {$failure['error']} (see the log)");
            }
        }

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
