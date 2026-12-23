<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Training\Analytics\Spike;
use App\Domain\Training\Payloads\LoadPayload;
use App\Models\AiRunToken;

/** Statistika -> Opterećenje (GET /api/v1/training/stats/load, LoadPayload). */
final class ReadinessLoadTool extends McpTool
{
    protected string $name = 'readiness_load';

    protected string $title = 'Load and readiness';

    protected string $description = <<<'TXT'
        Training load and readiness as the Opterećenje screen shows them, over a window (default 90 days; for a longer window ask without the daily rows and the spike sessions): daily load (every sport; partial = a session that day has no computable load, so the day is a floor), fitness (CTL), fatigue (ATL), form (TSB = yesterday's CTL - ATL), ACWR, ramp, monotony and strain per day and per week, the current position as sentences of the same shape in every band, metric tiers (A load; B CTL/ATL/TSB; C ACWR, ramp, monotony, strain - describe a Tier C number, never judge it or call it an injury risk) and the thresholds, morning recovery against the athlete's own 28-day baseline, the spike rule (each session against the biggest of the 30 days before: the only load signal with strong evidence, with the study's bands and hazard ratios; time and descent are descriptions), and the next A race. Fitness, fatigue, form and daily load are separate lanes: never put them on one scale. Check freshness: stale curves describe an earlier date.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        $window = Args::window('90d');
        $window['range']['description'] = 'Window: 30d, 90d, 180d, 12w, 6m, 1y, this-month, ytd... (default 90d).';

        return $window + [
            'include_daily' => ['type' => 'boolean', 'description' => 'Send the day-by-day rows (default true). For a window over about three months set it to false: the weekly rows, the current position and everything else stay.'],
            'include_spike_sessions' => ['type' => 'boolean', 'description' => 'Send every session of the spike rule (default true). For a window over about three months set it to false: only the sessions in a band of distance, time or descent stay, with the bands and the coverage.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $query = Args::query($args, ['range', 'start', 'end']);
        if (! isset($query['range']) && ! isset($query['start']) && ! isset($query['end'])) {
            $query['range'] = '90d';
        }
        $out = LoadPayload::build($this->context($run), $query);
        if (($args['include_daily'] ?? true) === false) {
            $out['daily'] = null;
            $out['daily_omitted'] = 'not requested: the weekly rows hold the same window';
        }
        if (($args['include_spike_sessions'] ?? true) === false && is_array($out['spikes']['sessions'] ?? null)) {
            // only the sessions in a band of any measure stay (their rows as the payload has them)
            $all = $out['spikes']['sessions'];
            $out['spikes']['sessions'] = array_values(array_filter($all, function (array $s): bool {
                foreach (array_keys(Spike::MEASURES) as $m) {
                    if (($s[$m]['band'] ?? null) !== null) {
                        return true;
                    }
                }

                return false;
            }));
            $out['spikes']['sessions_omitted'] = count($all) - count($out['spikes']['sessions']).' sessions in no band left out (not requested)';
        }

        return $out;
    }
}
