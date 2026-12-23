<?php

namespace App\Console\Commands;

use App\Domain\Push\Morning;
use App\Domain\Push\Vapid;
use App\Jobs\Push\SendMorningPushJob;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every 5 minutes (routes/console.php): queue the morning notification of every user whose
 * chosen local minute has come, who opted in, has a device and was not sent one today
 * (App\Domain\Push\Morning::due). Old dead devices are pruned on the way.
 */
class PushMorningCommand extends Command
{
    protected $signature = 'mp:push-morning {--dry-run : list who is due, queue nothing}';

    protected $description = 'Queue the morning Web Push notification for every user whose time has come';

    public function handle(): int
    {
        if (! Vapid::configured()) {
            $this->line('Web Push is not configured (no VAPID key): nothing to send.');

            return self::SUCCESS;
        }

        $ids = DB::table('push_subscriptions')->distinct()->pluck('user_id')->all();
        $users = User::query()->whereIn('id', $ids)->where('morning_push_enabled', true)->get();
        $queued = 0;
        foreach ($users as $user) {
            if (! Morning::due($user)) {
                continue;
            }
            $queued++;
            if (! $this->option('dry-run')) {
                SendMorningPushJob::dispatch((int) $user->getKey());
            }
        }

        // a device that failed every day for a month and never succeeded since is gone
        $pruned = $this->option('dry-run') ? 0 : DB::table('push_subscriptions')
            ->where('failure_count', '>=', 30)
            ->where(fn ($q) => $q->whereNull('last_success_at')->orWhere('last_success_at', '<', now()->subDays(30)))
            ->delete();

        $this->line(sprintf('%d user(s) due%s; %d dead device(s) pruned.', $queued, $this->option('dry-run') ? ' (dry run)' : ', queued', $pruned));

        return self::SUCCESS;
    }
}
