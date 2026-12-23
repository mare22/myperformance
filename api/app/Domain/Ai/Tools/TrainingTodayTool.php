<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Training\Payloads\TodayPayload;
use App\Models\AiRunToken;

/** The Danas screen (GET /api/v1/training/today, TodayPayload): the brief every coaching answer starts from. */
final class TrainingTodayTool extends McpTool
{
    protected string $name = 'training_today';

    protected string $title = 'Today (Danas)';

    protected string $description = <<<'TXT'
        The athlete's day as the Danas screen shows it - START EVERY COACHING ANSWER HERE. Returns today's date in their time zone, freshness (last sync, whether the load curves are behind: quote a number with the date it describes), the last activity, this week so far against the same days of last week (every sport, and runs only in week_runs; deltas name their baseline), morning recovery against their own 28-day baseline, form (fitness/fatigue/form, ACWR, ramp) with metric tiers and thresholds (Tier C = describe, never judge), the session-vs-biggest-of-30-days spike rule (the only load rule with strong evidence), the week strip with planned sessions from the training plan and the plan screen's own status for each (done, moved, skipped, missed, pending - open while a flex window still runs - or unknown when the watch has not synced; activities[].session_id null = outside the plan; never call a session missed that is not status missed), the latest check-in and which sessions are still unrated, and the next race. Null means missing, not zero. Takes no arguments.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    protected function properties(): array
    {
        return [];
    }

    protected function run(McpRun $run, array $args): array
    {
        return TodayPayload::build($this->context($run));
    }
}
