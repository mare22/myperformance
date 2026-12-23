<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Models\Activity;
use App\Models\DailyLoad;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;

/**
 * When this account last learned anything, and whether that matters.
 * CTL, ATL and TSB decay every calendar day, so a curve last computed on
 * Friday is not a description of Monday; an empty week reads as rest only if the watch synced.
 *
 * `stale` is the key to branch on; `reasons` carry a code (for the screen's own words) and the
 * numbers, and `note` is the English sentence for an agent, null whenever nothing is stale.
 */
final class Freshness
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx): array
    {
        $sync = SyncRun::query()->whereIn('status', ['ok', 'partial'])->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->first(['finished_at', 'source']);
        $lastActivity = Activity::query()->max('local_date');
        $lastActivity = $lastActivity === null ? null : substr((string) $lastActivity, 0, 10);
        $through = DailyLoad::query()->max('local_date');
        $through = $through === null ? null : substr((string) $through, 0, 10);
        $computed = DailyLoad::query()->max('computed_at');

        $syncAgeDays = null;
        $syncAgeHours = null;
        if ($sync?->finished_at !== null) {
            // elapsed time, not a calendar subtraction across time zones
            $seconds = max(0, CarbonImmutable::now()->getTimestamp() - $sync->finished_at->getTimestamp());
            $syncAgeDays = intdiv($seconds, 86400);
            $syncAgeHours = round($seconds / 3600, 1);
        }
        $metricsAge = $through === null ? null : Dates::diff($through, $ctx->today);

        $reasons = [];
        if ($metricsAge !== null && $metricsAge > 0) {
            $reasons[] = ['code' => 'curves_behind', 'through' => $through, 'days' => $metricsAge,
                'text' => "the load curves stop at {$through}, {$metricsAge} day(s) back, and CTL/ATL/TSB decay every day after that"];
        }
        if ($sync === null) {
            $reasons[] = ['code' => 'never_synced', 'text' => 'this account has never been synced'];
        } elseif ($syncAgeDays !== null && $syncAgeDays > 0) {
            $reasons[] = ['code' => 'sync_old', 'days' => $syncAgeDays, 'text' => "the last sync was {$syncAgeDays} day(s) ago"];
        }

        return [
            'today' => $ctx->today,
            'timezone' => $ctx->timezone,
            'last_sync_at' => $sync?->finished_at?->toIso8601String(),
            'last_sync_source' => $sync?->source?->value,
            'sync_age_days' => $syncAgeDays,
            'sync_age_hours' => $syncAgeHours,
            'last_activity_date' => $lastActivity,
            'last_activity_age_days' => $lastActivity === null ? null : Dates::diff($lastActivity, $ctx->today),
            'derived_at' => $computed === null ? null : CarbonImmutable::parse((string) $computed)->toIso8601String(),
            'metrics_through' => $through,
            'metrics_age_days' => $metricsAge,
            'stale' => $reasons !== [],
            'reasons' => array_map(static fn (array $r) => array_diff_key($r, ['text' => 1]), $reasons),
            'note' => $reasons === [] ? null
                : 'Stale: '.implode('; ', array_column($reasons, 'text')).'. These are not today\'s numbers until the next sync and derive.',
        ];
    }
}
