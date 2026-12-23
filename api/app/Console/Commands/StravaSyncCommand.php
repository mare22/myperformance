<?php

namespace App\Console\Commands;

use App\Domain\Strava\Budget;
use App\Domain\Strava\StravaConfig;
use App\Domain\Strava\StravaError;
use App\Domain\Strava\StravaSync;
use App\Jobs\Strava\StravaSyncJob;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Strava sync for connected accounts.
 *
 *   mp:strava-sync               queue a run for every account that is due (the scheduler, every
 *                                15 min): a backfill still pending, or no sync for poll_minutes
 *   mp:strava-sync {user}        run one user's sync now, in this process (id or email)
 *
 * Never while Strava's 429 window is open, never without credentials. Also prunes processed webhook
 * events older than event_retention_days.
 */
class StravaSyncCommand extends Command
{
    protected $signature = 'mp:strava-sync {user? : a user id or email: run that one now} {--mode=manual : the sync_runs mode of a run by hand}';

    protected $description = 'Queue (or run) the Strava sync of connected accounts';

    public function handle(StravaSync $sync): int
    {
        if (! StravaConfig::configured()) {
            $this->line('Strava is not configured (./mp strava sets it up): nothing to sync.');

            return self::SUCCESS;
        }

        if (($value = $this->argument('user')) !== null) {
            $user = ctype_digit((string) $value) ? User::query()->find((int) $value) : User::query()->where('email', mb_strtolower((string) $value))->first();
            if ($user === null) {
                $this->error('No such user.');

                return self::FAILURE;
            }
            try {
                $result = $sync->run($user, (string) $this->option('mode'));
            } catch (StravaError $e) {
                $this->error("Not synced: {$e->errorCode}");

                return self::FAILURE;
            }
            $c = $result['counts'];
            $this->line(sprintf('%s: %d summaries, %d details, %d streams, %d deleted; pending %d details, %d streams%s',
                $result['status'], $c['summaries'] ?? 0, $c['details'] ?? 0, $c['streams'] ?? 0, $c['deleted'] ?? 0,
                $c['pending_details'] ?? 0, $c['pending_streams'] ?? 0, $result['note'] ? " ({$result['note']})" : ''));

            return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
        }

        $pruned = DB::table('strava_webhook_events')->whereNotNull('processed_at')
            ->where('processed_at', '<', now()->subDays((int) config('strava.event_retention_days')))->delete();

        $blocked = Budget::snapshot()['blocked_until'];
        if ($blocked !== null) {
            $this->line("Strava's window is spent until {$blocked}: nothing queued.");

            return self::SUCCESS;
        }

        // maintenance: every connected account, read past the scope on purpose (no request here)
        $accounts = SourceConnection::acrossUsers()->strava()->whereNotNull('credential')->whereNull('disconnected_at')
            ->get(['id', 'user_id', 'last_synced_at']);
        $queued = 0;
        foreach ($accounts as $account) {
            $user = User::query()->find((int) $account->user_id);
            if ($user === null) {
                continue;
            }
            $pending = UserScope::actingAs($user, fn () => StravaSync::pending());
            $stale = $account->last_synced_at === null
                || CarbonImmutable::parse($account->last_synced_at)->lt(now()->subMinutes((int) config('strava.poll_minutes')));
            if ($pending['details'] + $pending['streams'] > 0 || $stale) {
                StravaSyncJob::dispatch((int) $user->getKey(), $pending['details'] + $pending['streams'] > 0 ? 'backfill' : 'scheduled');
                $queued++;
            }
        }
        $this->line(sprintf('%d sync run(s) queued of %d connected account(s); %d old webhook event(s) pruned.', $queued, $accounts->count(), $pruned));

        return self::SUCCESS;
    }
}
