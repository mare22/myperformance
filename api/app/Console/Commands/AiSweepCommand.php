<?php

namespace App\Console\Commands;

use App\Domain\Ai\Runs\RunControl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Ends the AI runs the worker lost (scheduler, every minute; routes/console.php): a run past its
 * timeout plus ai.runs.grace_s, a cancel mp-agent never answered, a run that was never handed
 * over, a queued chat run nobody started; and restarts a user's processing queue when its hand-over
 * was lost (App\Domain\Ai\Runs\RunControl::sweep).
 */
class AiSweepCommand extends Command
{
    protected $signature = 'mp:ai-sweep';

    protected $description = 'End AI runs that timed out or were lost, and restart waiting processing queues';

    public function handle(): int
    {
        $done = RunControl::sweep();
        $ended = $done['timed_out'] + $done['cancelled'] + $done['not_started'];
        if ($ended > 0) {
            Log::warning('AI sweep ended runs the worker lost', $done);
        }
        $this->line(json_encode($done) ?: '');

        return self::SUCCESS;
    }
}
