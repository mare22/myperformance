<?php

namespace App\Console\Commands;

use App\Jobs\DeriveDailyLoadJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Queues DeriveDailyLoadJob for every user whose local day has just begun, so daily_loads always
 * reaches the user's today (a rest day is a row with load 0, and CTL/ATL decay on it) even when
 * nothing was imported or derived. Scheduled hourly at :05 (routes/console.php): a user is due in
 * the hour after their local midnight, whatever their offset (:05 or :35 or :50 past it).
 *
 *   php artisan mp:daily-loads          users whose local time is 00:xx now
 *   php artisan mp:daily-loads --all    every user, whatever the hour (after a fix, by hand)
 *
 * Active users with at least one activity only. Output is counts.
 */
class QueueDailyLoadsCommand extends Command
{
    protected $signature = 'mp:daily-loads
        {--all : Every active user with activities, whatever their local time}';

    protected $description = 'Queue the daily load rebuild for users whose local day just began';

    public function handle(): int
    {
        $withActivities = DB::table('activities')->whereNull('deleted_at')->distinct()->pluck('user_id')->all();
        $users = User::query()->whereIn('id', $withActivities === [] ? [0] : $withActivities)
            ->orderBy('id')->get(['id', 'timezone']);

        $queued = 0;
        foreach ($users as $user) {
            $local = CarbonImmutable::now($user->timezone ?: User::DEFAULT_TIMEZONE);
            if ($this->option('all') || $local->hour === 0) {
                DeriveDailyLoadJob::dispatch((int) $user->id);
                $queued++;
            }
        }

        $this->info(sprintf('Queued the daily load for %d of %d user(s).', $queued, $users->count()));

        return self::SUCCESS;
    }
}
