<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Training\Payloads\EfficiencyPayload;
use App\Domain\Training\Payloads\EffortHistoryPayload;
use App\Domain\Training\Payloads\Filters;
use App\Domain\Training\Payloads\RecordsPayload;
use App\Domain\Training\Payloads\VolumePayload;
use App\Models\AiRunToken;

/**
 * Statistics (volume and comparisons), efficiency at a fixed heart rate, and Records (bests,
 * races with predictions, one distance's history): VolumePayload, EfficiencyPayload,
 * RecordsPayload, EffortHistoryPayload - the screens' own answers.
 */
final class StatsTool extends McpTool
{
    protected string $name = 'stats';

    protected string $title = 'Statistics and records';

    protected string $description = <<<'TXT'
        Training statistics as the Statistics and Records screens compute them. view=volume (default): totals and buckets (day/week/month) over a filtered window (default runs over 12 weeks) with a comparison (prior window, last year, two years ago, or none) whose baseline is named; deltas carry better only for pace and GAP (volume is described, never judged); missing counts and caveats. view=efficiency: monthly efficiency factor and decoupling, and pace at a fixed heart-rate band (months, band_zone) - the honest answer to "is my pace at the same heart rate improving". view=records: best efforts with progression, critical speed, and races upcoming (with predictions: always a range, and a race with no predictable finish says why - report the reason, never extrapolate) and past (result against goal). view=efforts: every effort of one standard distance (name, e.g. 5k, 10k, half_marathon).
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [
            'view' => ['type' => 'string', 'enum' => ['volume', 'efficiency', 'records', 'efforts'], 'description' => 'Which statistics (default volume).'],
        ] + Args::filters('runs', '12w') + [
            'bucket' => ['type' => 'string', 'enum' => ['day', 'week', 'month'], 'description' => 'volume: bucket size (default week).'],
            'compare' => ['type' => 'string', 'enum' => ['prior', 'last_year', 'two_years', 'none'], 'description' => 'volume: what to compare with (default prior = the same length just before).'],
            'align' => ['type' => 'string', 'enum' => ['weekday', 'date'], 'description' => 'volume, last_year/two_years: shift by 364 days (weekday, default) or by calendar date.'],
            'cumulative' => ['type' => 'string', 'enum' => ['none', 'year', 'month'], 'description' => 'volume: running totals (default none).'],
            'months' => ['type' => 'integer', 'minimum' => 3, 'maximum' => 60, 'description' => 'efficiency: months back (default 12).'],
            'band_zone' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9, 'description' => 'efficiency: the heart-rate zone (0-based) to hold runs to (default 1).'],
            'form_days' => ['type' => 'integer', 'minimum' => 14, 'maximum' => 1095, 'description' => 'records: days of form the predictions read (default 180).'],
            'name' => ['type' => 'string', 'maxLength' => 40, 'description' => 'efforts: the distance name (5k, 10k, half_marathon, 1k, mile, ...).'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);

        return match ($args['view'] ?? 'volume') {
            'efficiency' => EfficiencyPayload::build($ctx, Args::query($args, ['months', 'band_zone'])),
            'records' => RecordsPayload::build($ctx, Args::query($args, ['form_days'])),
            'efforts' => EffortHistoryPayload::build($ctx, Args::query($args, ['name'])),
            default => VolumePayload::build($ctx, Args::query($args, [...Filters::KEYS, 'bucket', 'compare', 'align', 'cumulative'])),
        };
    }
}
