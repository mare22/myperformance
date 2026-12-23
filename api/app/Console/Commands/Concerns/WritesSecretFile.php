<?php

namespace App\Console\Commands\Concerns;

use RuntimeException;

/**
 * A secret (a temporary password) goes to a file the operator names, created owner-only and never
 * overwritten, and never to the terminal. The path is inside the container; mount a host folder to
 * reach it from the host.
 */
trait WritesSecretFile
{
    /** @throws RuntimeException when the file exists or its folder is not writable */
    protected function assertSecretFileWritable(string $path): void
    {
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException("{$path} already exists; move it away first (it is never overwritten).");
        }

        $dir = dirname($path);

        if (! is_dir($dir) || ! is_writable($dir)) {
            throw new RuntimeException("The folder {$dir} does not exist or is not writable.");
        }
    }

    /** Created exclusively (fails if the file appeared meanwhile), owner-only from the first byte. */
    protected function writeSecretFile(string $path, string $secret): void
    {
        $previous = umask(0077);

        try {
            $handle = @fopen($path, 'x');

            if ($handle === false) {
                throw new RuntimeException("cannot create {$path}");
            }

            fwrite($handle, $secret.PHP_EOL);
            fclose($handle);
        } finally {
            umask($previous);
        }

        chmod($path, 0600);
    }
}
