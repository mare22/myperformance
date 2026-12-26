<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Training\Payloads\Filters;
use App\Domain\Training\Payloads\ZonesPayload;
use App\Models\AiRunToken;

/** Statistics -> Zones (GET /api/v1/training/stats/zones, ZonesPayload). */
final class ZoneTimeTool extends McpTool
{
    protected string $name = 'zone_time';

    protected string $title = 'Time in zones';

    protected string $description = <<<'TXT'
        Time in heart-rate, pace or GAP zones over a filtered window (default runs over 12 weeks), as the Zones screen shows it: totals per zone with share and sessions, and per bucket (day/week/month; auto = month above 92 days). State no_sessions is a real zero, no_zone_data a gap (null seconds). The zone bounds are the athlete's explicit set in force at the window's end (and which sets were in force inside it). coverage names the sessions without zone time and why (no signal, no stream, not derived) - say the coverage with the numbers. Zone indices are 0-based, slowest first.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return Args::filters('runs', '12w') + [
            'model' => ['type' => 'string', 'enum' => ['hr', 'gap', 'pace'], 'description' => 'Zones by heart rate (default), grade-adjusted pace or pace.'],
            'bucket' => ['type' => 'string', 'enum' => ['auto', 'day', 'week', 'month'], 'description' => 'Bucket size (default auto).'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        return ZonesPayload::build($this->context($run), Args::query($args, [...Filters::KEYS, 'model', 'bucket']));
    }
}
