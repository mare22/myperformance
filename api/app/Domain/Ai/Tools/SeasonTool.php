<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Plans\Payloads\SeasonPayload;
use App\Models\AiRunToken;

/** The Sezona screen's twin (GET /api/v1/plan/season, SeasonPayload): the season week by week. */
final class SeasonTool extends McpTool
{
    protected string $name = 'season';

    protected string $title = 'Season';

    protected string $description = <<<'TXT'
        The season as the Sezona screen shows it: one row per week from the plan's first week (or this week) to the goal race and past it to the season's end (`until` extends it). Each week: the plan's kind (build/deload/peak/taper/race/recovery), purpose, planned km/load/time (floors when a load is a dash, never a zero), what happened (all sports; runs apart), the plan-vs-actual counts (never a percentage), the races that week and the life events the athlete added (weddings, travel, work - what they adjust the plan around). Also the goal race with its countdown, every race from the window on with priority, distance, climb and a prediction when the race is predictable (a backyard race is not), the plan's phases, focus_index (this week's row) and a Tier C fitness projection over the plan's own loads that stops where the plan gives no load and at the plan's end: describe it, never present it as a forecast or a verdict.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [
            'plan_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A plan by id (default the plan in force).'],
            'until' => Args::DATE + ['description' => 'A later season end (YYYY-MM-DD); default the goal race or the plan\'s end, whichever is later.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $query = [];
        if (isset($args['plan_id'])) {
            $query['plan'] = (string) $args['plan_id'];
        }
        if (isset($args['until'])) {
            $query['until'] = (string) Args::date($args['until'], 'until');
        }

        return SeasonPayload::build($this->context($run), $query);
    }
}
