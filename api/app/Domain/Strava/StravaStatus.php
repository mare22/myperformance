<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Models\Enums\SyncSource;
use App\Models\SourceConnection;
use App\Models\SyncRun;
use App\Models\User;

/**
 * GET /api/v1/strava: what the settings screen draws.
 *
 * `available` false with `reason` `not_configured` (no credentials on the server yet) hides the
 * connect button. Never a token, never the budget's
 * raw headers: `rate_limit` says only ok / waiting / blocked and until when.
 */
final class StravaStatus
{
    /** @return array<string, mixed> */
    public static function for(User $user): array
    {
        $configured = StravaConfig::configured();
        $reason = $configured ? null : 'not_configured';

        $account = $user->stravaConnection()->first();
        $connected = $account !== null && $account->credential !== null && $account->disconnected_at === null;
        $last = SyncRun::query()->where('source', SyncSource::Strava)->orderByDesc('started_at')->orderByDesc('id')->first();

        return [
            'configured' => $configured,
            'available' => $reason === null,
            'reason' => $reason,
            'connected' => $connected,
            'account' => $account === null ? null : self::account($account),
            'pending' => $connected ? StravaSync::pending() : null,
            // the denominators of the backfill's progress (pending is what is left of them)
            'backfill' => $connected ? StravaSync::totals() : null,
            'rate_limit' => $configured ? self::rateLimit() : null,
            'last_run' => $last === null ? null : self::run($last),
            'scopes_required' => StravaConfig::scopes(),
        ];
    }

    /**
     * Strava's limits as the screen says them: `ok`, `waiting` (a run would stop at the safety
     * margin: the window is nearly spent) or `blocked` (Strava answered 429), with the window and
     * when it resets. The application's budget, shared by every account (never the raw counts).
     *
     * @return array{state: string, window: ?string, until: ?string}
     */
    private static function rateLimit(): array
    {
        $state = Budget::state();
        if ($state['blocked_until'] !== null) {
            return ['state' => 'blocked', 'window' => (string) ($state['blocked_window'] ?? 'short'), 'until' => (string) $state['blocked_until']];
        }
        if ($state['known'] && Budget::dailyRemaining($state) <= (int) config('strava.daily_safety')) {
            return ['state' => 'waiting', 'window' => 'daily', 'until' => Budget::nextUtcMidnight()->toIso8601String()];
        }
        if ($state['known'] && Budget::shortRemaining($state) <= (int) config('strava.short_safety')) {
            return ['state' => 'waiting', 'window' => 'short', 'until' => Budget::nextQuarter()->toIso8601String()];
        }

        return ['state' => 'ok', 'window' => null, 'until' => null];
    }

    /** @return array<string, mixed> */
    private static function account(SourceConnection $account): array
    {
        return [
            'athlete_id' => StravaId::wire($account->external_account_id === null ? null : (int) $account->external_account_id),
            'scopes' => $account->scopes,
            'connected_at' => $account->connected_at?->toIso8601String(),
            'disconnected_at' => $account->disconnected_at?->toIso8601String(),
            'last_synced_at' => $account->last_synced_at?->toIso8601String(),
            'last_error' => $account->last_error,
            'last_error_at' => $account->last_error_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function run(SyncRun $run): array
    {
        $counts = is_array($run->counts) ? $run->counts : [];

        return [
            'id' => $run->id,
            'mode' => $run->mode,
            'status' => $run->status->value,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'requests' => $run->requests,
            'note' => $run->note,
            'counts' => array_intersect_key($counts, array_flip(['summaries', 'details', 'streams', 'deleted', 'pending_details', 'pending_streams', 'rows_changed'])),
        ];
    }
}
