<?php

namespace App\Console\Commands;

use App\Domain\Garmin\GarminConfig;
use App\Domain\Garmin\GarminProvider;
use App\Domain\Sources\SourceError;
use App\Domain\Sources\SourceSync;
use App\Jobs\Sources\SourceSyncJob;
use App\Models\Enums\SourceProvider;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Garmin sync for connected accounts.
 *
 *   mp:garmin-sync               queue a run for every account that is due (the scheduler, every
 *                                15 min): a backfill still pending, or no sync for poll_minutes
 *   mp:garmin-sync {user}        run one user's sync now, in this process (id or email)
 *
 * Never while Garmin is switched off (garmin.enabled), never for a paused connection or a key
 * Garmin refused (the user pastes a new one).
 */
class GarminSyncCommand extends Command
{
    protected $signature = 'mp:garmin-sync {user? : a user id or email: run that one now} {--mode=manual : the sync_runs mode of a run by hand}';

    protected $description = 'Queue (or run) the Garmin sync of connected accounts';

    public function handle(SourceSync $sync, GarminProvider $garmin): int
    {
        if (! GarminConfig::enabled()) {
            $this->line('Garmin is switched off (garmin.enabled): nothing to sync.');

            return self::SUCCESS;
        }
        if (($value = $this->argument('user')) !== null) {
            $user = ctype_digit((string) $value) ? User::query()->find((int) $value) : User::query()->where('email', mb_strtolower((string) $value))->first();
            if ($user === null) {
                $this->error('No such user.');

                return self::FAILURE;
            }
            try {
                $result = $sync->run($user, SourceProvider::Garmin, (string) $this->option('mode'));
            } catch (SourceError $e) {
                $this->error("Not synced: {$e->errorCode}");

                return self::FAILURE;
            }
            $c = $result['counts'];
            $this->line(sprintf('%s: %d summaries, %d details, %d files, %d deleted; pending %d details, %d files%s',
                $result['status'], $c['summaries'] ?? 0, $c['details'] ?? 0, $c['streams'] ?? 0, $c['deleted'] ?? 0,
                $c['pending_details'] ?? 0, $c['pending_streams'] ?? 0, $result['note'] ? " ({$result['note']})" : ''));

            return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
        }

        // maintenance: every live Garmin connection, read past the scope on purpose (no request here)
        $connections = SourceConnection::acrossUsers()->garmin()->live()->get(['id', 'user_id', 'last_synced_at', 'paused_until', 'last_error']);
        $queued = 0;
        foreach ($connections as $connection) {
            $user = User::query()->find((int) $connection->user_id);
            if ($user === null || $connection->last_error === 'key_invalid'
                || ($connection->paused_until !== null && $connection->paused_until->isFuture())) {
                continue;
            }
            $pending = UserScope::actingAs($user, fn () => SourceSync::pending($garmin));
            $stale = $connection->last_synced_at === null
                || CarbonImmutable::parse($connection->last_synced_at)->lt(now()->subMinutes((int) config('garmin.poll_minutes')));
            if ($pending['details'] + $pending['streams'] > 0 || $stale) {
                SourceSyncJob::dispatch((int) $user->getKey(), SourceProvider::Garmin->value, $pending['details'] + $pending['streams'] > 0 ? 'backfill' : 'scheduled');
                $queued++;
            }
        }
        $this->line(sprintf('%d Garmin sync run(s) queued of %d connected account(s).', $queued, $connections->count()));

        return self::SUCCESS;
    }
}
