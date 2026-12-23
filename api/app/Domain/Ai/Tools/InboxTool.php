<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Wellness\Inbox;
use App\Models\AiRunToken;

/** The Za upis sheet's twin (GET /api/v1/wellness/inbox, Inbox::build), read only. */
final class InboxTool extends McpTool
{
    protected string $name = 'inbox';

    protected string $title = 'Za upis (what the app is asking)';

    protected string $description = <<<'TXT'
        What the app is asking the athlete to fill in right now (the Za upis sheet), read only: sessions from the last 48 hours (counted from each session's START) over five minutes and not a commute that still need a rating (Borg CR10) or, for a gym session, its exercises; today's morning check-in while it is due (04:00-14:00 local and nothing answered yet); what was settled (answered by the data, or saved/skipped by the athlete); the backlog of older unrated sessions; the rules as data; and freshness (a stale sync means sessions the list has not heard of). Use it so an answer does not contradict what the app is asking, and to remind gently - never to nag: a skipped question is the athlete's decision.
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
        return Inbox::build($this->context($run));
    }
}
