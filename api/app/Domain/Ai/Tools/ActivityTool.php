<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Strength\Payloads\ActivityStrengthPayload;
use App\Domain\Training\Payloads\ActivityPayload;
use App\Models\Activity;
use App\Models\AiRunToken;

/**
 * One session in full (GET /api/v1/training/activities/{id}, ActivityPayload), plus its gym block
 * for a gym sport. The route's real coordinates are left out: a route starts at home, and the
 * model never needs a position.
 */
final class ActivityTool extends McpTool
{
    protected string $name = 'activity';

    protected string $title = 'One activity';

    protected string $description = <<<'TXT'
        One session in full, by its id from the activities tool (ids are the app's own, not Strava's): the shaped row, metrics (GAP, NGP, decoupling, efficiency factor, intensity factor, load with its source and basis, rTSS/hrTSS/TRIMP, VAM, descent) with their tiers, figures that do not apply (not_applicable), splits, laps, best efforts with their rank among every effort of that name, heart-rate and pace zone time under the zone set valid on that date (or the reason there is none), the session RPE and note, that day's journal (entries dated that day, and in followups what was written that day under an injury or an illness: a rating 0-10 where 0 = no pain or feeling fine and 10 = the worst, null = not rated), check-in and load, the spike rule for this session (distance studied; time and descent are descriptions) and the neighbouring ids. A gym session also carries its sets (strength). Coordinates are never sent.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [
            'id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999999999999999999, 'description' => 'The activity id (the app\'s own, from the activities tool).'],
        ];
    }

    protected function required(): array
    {
        return ['id'];
    }

    protected function run(McpRun $run, array $args): array
    {
        /** @var Activity|null $activity */
        $activity = Activity::query()->find((int) $args['id']);
        if ($activity === null) {
            throw ToolError::of('not_found', 'No activity with that id for this athlete. Ids come from the activities tool (not Strava ids).');
        }
        $ctx = $this->context($run);
        $out = ActivityPayload::build($ctx, $activity);
        if (is_array($out['route'] ?? null)) {
            $out['route'] = [
                'available' => ($out['route']['track'] ?? null) !== null,
                'points' => $out['route']['points'] ?? null,
                'source' => $out['route']['source'] ?? null,
                'reason' => $out['route']['reason'] ?? null,
                'coordinates' => 'not sent: positions never leave the map',
            ];
        }
        if (in_array($activity->sport_type, Activity::GYM, true)) {
            $strength = ActivityStrengthPayload::build($ctx, $activity);
            $out['strength'] = $strength['session'] ?? null;
            $out['strength_candidates'] = $strength['candidates'] ?? [];
        }

        return $out;
    }
}
