<?php

namespace App\Console\Commands;

use App\Actions\Users\GenerateTemporaryPassword;
use App\Actions\Users\ResetTemporaryPassword;
use App\Console\Commands\Concerns\WritesSecretFile;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gives an account a new temporary password (written to a 600 file, never printed): the way back
 * in after a forgotten password. The user signs in with it within User::TEMPORARY_PASSWORD_HOURS
 * and has to choose a new password; two-factor is unchanged. Every open session of the account
 * ends.
 *
 *   php artisan mp:user-reset-password someone@example.com --password-file=/secrets/x.txt
 */
class ResetUserPasswordCommand extends Command
{
    use WritesSecretFile;

    protected $signature = 'mp:user-reset-password
        {email : The account\'s email address}
        {--password-file= : Required. Where to write the temporary password (created with mode 600, never overwritten)}';

    protected $description = 'Give a user a new temporary password, written to a file (never printed)';

    public function handle(GenerateTemporaryPassword $generate, ResetTemporaryPassword $reset): int
    {
        $path = (string) $this->option('password-file');

        if ($path === '') {
            $this->error('--password-file is required: the temporary password is written there, never printed.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account has that email address.');

            return self::FAILURE;
        }

        try {
            $this->assertSecretFileWritable($path);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // The file first: if it cannot be written, the account keeps its old password.
        $password = $generate();

        try {
            $this->writeSecretFile($path, $password);
        } catch (Throwable $e) {
            $this->error('Could not write the password file, so nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        try {
            $reset($user, $password);
        } catch (Throwable $e) {
            @unlink($path);
            $this->error('Could not save the new password, so nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'New temporary password for %s (id %d) is in %s (mode 600). It expires in %d hours and must be changed after signing in.',
            $user->email,
            $user->id,
            $path,
            User::TEMPORARY_PASSWORD_HOURS,
        ));

        return self::SUCCESS;
    }
}
