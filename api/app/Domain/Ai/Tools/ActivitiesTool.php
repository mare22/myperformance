<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Tools\Support\Args;
use App\Domain\Training\Payloads\ActivitiesPayload;
use App\Domain\Training\Payloads\Filters;
use App\Models\AiRunToken;

/** The Training feed (GET /api/v1/training/activities, ActivitiesPayload) with the full filter contract. */
final class ActivitiesTool extends McpTool
{
    protected string $name = 'activities';

    protected string $title = 'Activities';

    protected string $description = <<<'TXT'
        The athlete's sessions, newest first by default, through the same filter contract as the Training screen: a window (range or start/end; default all), sport (Strava sport_type verbatim, or runs/foot/strength/all; default every sport), workout type, distance/climb/time/heart-rate/load/intensity/decoupling ranges, GPS, rated or not, name search; sort and page. Each row is shaped once: one moving pace on foot only, the measured climb, figures the sport cannot have named in not_applicable (blank, not missing), derived {metrics, pending}, heart-rate zone time and medals. The answer says what narrowed it (filters.active), what could not be read (filters.unreadable) and which sports matched nothing (filters.unknown_sports): check those before calling anything a quiet week. Quote pace_s_per_km (moving time over distance), never 1000/average speed.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return Args::filters('all sports', 'all') + [
            'sort' => ['type' => 'string', 'enum' => ['date', 'distance', 'time', 'pace', 'climb', 'hr', 'load', 'if', 'decoupling', 'span'], 'description' => 'Sort key (default date). A missing or not-applicable figure sorts last either way.'],
            'dir' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'description' => 'Default desc.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Rows per page, 1-50 (default 20). has_more says whether there is a next page.'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'description' => 'Rows to skip (paging).'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $query = Args::query($args, [...Filters::KEYS, 'sort', 'dir', 'limit', 'offset']);
        $query['limit'] ??= '20';
        $query['shapes'] = '0'; // route pictures are for the screen, not the model

        return ActivitiesPayload::build($this->context($run), $query);
    }
}
