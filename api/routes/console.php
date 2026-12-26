<?php

use Illuminate\Support\Facades\Schedule;

// The alarm on Redis memory (App\Console\Commands\CheckRedisMemoryCommand): a warning in the log
// at 75 % of maxmemory, an error at 90 %.
Schedule::command('mp:redis-memory')->everyFiveMinutes()->withoutOverlapping();

// Just after each user's local midnight: the daily load gains the new day (a rest day is a row).
Schedule::command('mp:daily-loads')->hourlyAt(5)->withoutOverlapping();

// AI runs the worker lost (a timeout, an unanswered cancel, a run never handed over) end here,
// and a user's processing queue whose hand-over was lost starts again (App\Console\Commands\AiSweepCommand).
Schedule::command('mp:ai-sweep')->everyMinute()->withoutOverlapping();

// Strava: queue a sync for every connected account that is due - a backfill
// still pending, or no sync for an hour - just after each 15-minute rate-limit window resets.
// Does nothing without credentials.
Schedule::command('mp:strava-sync')->cron('2,17,32,47 * * * *')->withoutOverlapping();

// Garmin: the same for Garmin connections, five minutes later; nothing while
// garmin.enabled is off, never for a paused connection or a key Garmin refused.
Schedule::command('mp:garmin-sync')->cron('7,22,37,52 * * * *')->withoutOverlapping();

// Photos nobody kept (App\Domain\Photos\PhotoSweep): uploads never saved with a meal and the
// photos of deleted meals, a day after they were let go, with their files.
Schedule::command('mp:photos-sweep')->hourlyAt(25)->withoutOverlapping();

// Web Push: the morning notification of every user whose local minute has come.
Schedule::command('mp:push-morning')->everyFiveMinutes()->withoutOverlapping();
