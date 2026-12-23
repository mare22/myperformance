<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\AiJob;
use App\Models\Enums\AiProvider;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What a user's AI has cost this month (their own calendar month, in their time zone), from the
 * tokens and cost every run stores on its ai_jobs row. The budget of an API key counts the runs
 * made on an API key only: a subscription's runs are reported (the CLI prices them) but cost the
 * user nothing extra.
 */
final class Usage
{
    /** The first instant of the user's current month, in UTC. */
    public static function monthStart(User $user): CarbonImmutable
    {
        $tz = $user->timezone ?: User::DEFAULT_TIMEZONE;

        return CarbonImmutable::now($tz)->startOfMonth()->utc();
    }

    /** @return array<string, mixed> */
    public static function monthToDate(User $user, ?AiProvider $provider = null, ?float $budget = null): array
    {
        $since = self::monthStart($user);
        $rows = AiJob::query()->where('created_at', '>=', $since)
            ->selectRaw("count(*) as runs,
                coalesce(sum(cost_usd), 0) as cost,
                coalesce(sum(case when provider = 'api_key' then cost_usd end), 0) as api_cost,
                coalesce(sum(input_tokens), 0) as input_tokens,
                coalesce(sum(output_tokens), 0) as output_tokens,
                coalesce(sum(cache_read_tokens), 0) as cache_read_tokens,
                coalesce(sum(cache_write_tokens), 0) as cache_write_tokens,
                count(*) filter (where result->>'usage_partial' = 'true') as partial_runs")
            ->first();
        $apiCost = round((float) ($rows->api_cost ?? 0), 6);
        $applies = $provider === AiProvider::ApiKey && $budget !== null;

        return [
            'month' => CarbonImmutable::now($user->timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m'),
            'since' => $since->toIso8601String(),
            'runs' => (int) ($rows->runs ?? 0),
            'cost_usd' => round((float) ($rows->cost ?? 0), 6),
            'api_key_cost_usd' => $apiCost,
            'input_tokens' => (int) ($rows->input_tokens ?? 0),
            'output_tokens' => (int) ($rows->output_tokens ?? 0),
            'cache_read_tokens' => (int) ($rows->cache_read_tokens ?? 0),
            'cache_write_tokens' => (int) ($rows->cache_write_tokens ?? 0),
            // runs whose tokens are floors and whose cost is estimated or reserved (a Stop mid-answer,
            // a lost result): the totals above are then a floor too
            'partial_runs' => (int) ($rows->partial_runs ?? 0),
            'budget_usd' => $applies ? $budget : null,
            'remaining_usd' => $applies ? max(0.0, round($budget - $apiCost, 6)) : null,
            'over_budget' => $applies && $apiCost >= $budget,
        ];
    }

    /** The API-key spend this month (what a budget is checked against). */
    public static function apiKeySpend(User $user): float
    {
        return round((float) AiJob::query()->where('created_at', '>=', self::monthStart($user))
            ->where('provider', AiProvider::ApiKey->value)->sum('cost_usd'), 6);
    }
}
