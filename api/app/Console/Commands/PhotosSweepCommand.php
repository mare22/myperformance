<?php

namespace App\Console\Commands;

use App\Domain\Photos\PhotoSweep;
use Illuminate\Console\Command;

/**
 * Deletes photos nobody kept (scheduler, hourly; routes/console.php): uploads never saved with a
 * meal and the photos of deleted meals, a day after they were let go, with their files
 * (App\Domain\Photos\PhotoSweep).
 */
class PhotosSweepCommand extends Command
{
    protected $signature = 'mp:photos-sweep';

    protected $description = 'Delete photos left unattached for a day (uploads never saved, deleted meals\' photos)';

    public function handle(): int
    {
        $this->line(json_encode(PhotoSweep::run()) ?: '');

        return self::SUCCESS;
    }
}
