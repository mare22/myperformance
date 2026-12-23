<?php

namespace App\Console\Commands;

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportReport;
use App\Domain\Import\ImportRunner;
use App\Domain\Training\Derive\Deriver;
use App\Models\Activity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoNutrition;
use Database\Seeders\DemoSeason;
use Database\Seeders\DemoStrength;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Fills a THROWAWAY account with a synthetic season (Database\Seeders\DemoSeason): about 150
 * activities over six months with streams, GPS in public parks inside the basemap's region, a
 * profile with zones, check-ins, session ratings, a journal (an open injury written about day by
 * day, a closed one and a cold with their threads, a note, weigh-ins), three races, a plan
 * with weeks of every kind (a skipped, a moved and a missed session) and two life events;
 * --unsynced=N leaves the last N days' activities out, so the plan shows its unknown state. It writes
 * the season as an import snapshot in a temporary folder and runs the real importer (training and
 * plans) and the real derive on it, so metrics, zone times, tracks and daily loads exist exactly
 * as for imported data. The snapshot is deleted afterwards; the raw store keeps its copy (it goes
 * with the account).
 *
 *   php artisan mp:demo-seed e2e-shots-x-1@example.com
 *   php artisan mp:demo-seed e2e-shots-x-1@example.com --seed=7 --today=2026-11-13 --days=182
 *
 * Only a throwaway (E2eUserCommand::THROWAWAY, never user 1) with no activities yet. Seeded and
 * reproducible: the same --seed and --today give the same season. Its words are in the account's
 * language (mp:e2e-user create --locale), its numbers the same in either. Output is counts only.
 */
class E2eDemoSeedCommand extends Command
{
    protected $signature = 'mp:demo-seed
        {email : A throwaway account (e2e-...@example.com) with no activities yet}
        {--seed=20261113 : The generator\'s seed}
        {--days=182 : How many days of history (56-400)}
        {--today= : The athlete\'s local today, YYYY-MM-DD (default: now in their time zone)}
        {--unsynced=0 : Leave the last N days\' activities out (0-7): "the watch has not synced since", the plan\'s unknown state}
        {--json : Print the result as JSON}';

    protected $description = 'Fill a throwaway account with a synthetic season through the real import and derive';

    public function handle(ImportRunner $import, Deriver $deriver): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();
        if ($user === null || ! E2eUserCommand::isThrowaway($user->email) || (int) $user->getKey() === 1) {
            $this->error('mp:demo-seed fills only a throwaway account (e2e-...@example.com; mp:e2e-user create).');

            return self::FAILURE;
        }
        if (Activity::forUser($user)->withTrashed()->exists()) {
            $this->error('That account has activities already; seed a fresh throwaway.');

            return self::FAILURE;
        }

        $days = (int) $this->option('days');
        $value = $this->option('today');
        if ($value !== null && $value !== '') {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                $this->error('--today must be a date: YYYY-MM-DD.');

                return self::FAILURE;
            }
            $today = CarbonImmutable::parse((string) $value, $user->timezone);
            // a fixed day: the season is written as of that day's evening
            $now = $today->setTime(21, 0);
        } else {
            $now = CarbonImmutable::now($user->timezone);
            $today = $now->startOfDay();
        }

        $started = microtime(true);
        $snapshot = sys_get_temp_dir().'/mp-demo-'.$user->getKey().'-'.bin2hex(random_bytes(6));
        try {
            $unsynced = (int) $this->option('unsynced');
            $demo = new DemoSeason((int) $this->option('seed'), $today, $days, $unsynced, $user->locale);
            $season = $demo->write($snapshot, $now);

            $context = new ImportContext($snapshot, (string) config('import.raw_root'));
            $result = $import->run($user, $context, $import->resolve(['training', 'plans']));
            $failed = array_values(array_filter($result['reports'], fn (ImportReport $r) => $r->failed()));
            if ($failed !== []) {
                foreach ($failed as $report) {
                    $this->error("{$report->importer}: {$report->error()}");
                }

                return self::FAILURE;
            }

            $derived = $deriver->run($user, $deriver->select($user, Deriver::ALL), null, $today->format('Y-m-d'));
            $season['strength'] = (new DemoStrength((int) $this->option('seed'), $today))->seed($user);
            $season['nutrition'] = (new DemoNutrition((int) $this->option('seed'), $today))->seed($user);
            $season['life_events'] = $demo->seedLifeEvents($user);
            $season['journal_followups'] = $demo->seedThreads($user);
        } catch (Throwable $e) {
            report($e);
            $this->error('The demo season failed: '.class_basename($e).': '.$e->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($snapshot);
        }

        $out = [
            'user_id' => $user->getKey(),
            'today' => $today->format('Y-m-d'),
            'seed' => (int) $this->option('seed'),
            'season' => $season,
            'derive' => array_diff_key($derived, ['failures' => true]),
            'seconds' => round(microtime(true) - $started, 1),
        ];
        if ($this->option('json')) {
            $this->line((string) json_encode($out, JSON_PRETTY_PRINT));
        } else {
            $this->info(sprintf(
                'Demo season for user %d: %d activities (%s), %d check-ins, %d ratings, %d plan weeks; derived %d (%d with HR zones, %d with a track), %d daily loads, in %.1f s.',
                $user->getKey(), $season['activities'],
                implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($season['by_sport']), $season['by_sport'])),
                $season['checkins'], $season['rpes'], $season['plan_weeks'],
                $derived['activities'], $derived['with_hr_zones'], $derived['with_track'], $derived['daily_loads'], $out['seconds'],
            ));
        }
        if ($derived['failed'] > 0) {
            $this->warn($derived['failed'].' activities failed to derive (see the log).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
