<?php

declare(strict_types=1);

namespace App\Domain\Ai\Runs;

use App\Domain\Ai\Access;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use App\Models\Enums\AiJobKind;
use App\Models\Enums\AiJobStatus;
use App\Models\User;

/**
 * POST /api/v1/ai/settings/test: a tiny real run on the user's own credential (one short answer,
 * no tool call needed), followed like any other run. It proves the credential, the model and
 * the whole path through mp-agent; its cost counts like any run's. Kind chat with
 * input.purpose = test and no thread.
 */
final class TestRun
{
    public static function start(User $user): AiJob
    {
        $settings = Access::assertCanStart($user, Access::TEST);
        $job = AiJob::query()->create([
            'kind' => AiJobKind::Chat->value,
            'status' => AiJobStatus::Queued->value,
            'input' => ['purpose' => 'test'],
            'provider' => $settings->provider?->value,
            'model' => (string) $settings->model,
            'effort' => (string) $settings->effort,
        ]);
        StartAgentRunJob::dispatch((int) $job->getKey())->afterCommit();

        return $job->refresh();
    }
}
