<?php

namespace App\Console\Commands;

use App\Actions\Users\ResetTwoFactor;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Turns an account's two-factor off from the server console: the way back in when both the
 * authenticator phone and the recovery codes are lost (ResetTwoFactor). The TOTP secret, the
 * recovery codes and the confirmation are cleared, the session epoch is raised so every open
 * session ends on its next request, remember-me cookies stop working and API tokens are deleted;
 * the next sign-in needs the account's password alone (mp:user-reset-password when that is lost
 * too), and two-factor is turned on again in Settings. Asks first unless --force; prints no
 * secret (there is none to print).
 *
 *   php artisan mp:user-reset-2fa someone@example.com [--force]
 */
class ResetUserTwoFactorCommand extends Command
{
    protected $signature = 'mp:user-reset-2fa
        {email : The account\'s email address}
        {--force : Reset without asking (for a script)}';

    protected $description = 'Turn an account\'s two-step verification off: every session ends, the next sign-in needs the password alone';

    public function handle(ResetTwoFactor $reset): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account has that email address.');

            return self::FAILURE;
        }

        $had = $user->two_factor_confirmed_at !== null ? 'on' : ($user->two_factor_secret !== null ? 'started, not confirmed' : 'off');
        $question = sprintf(
            'Turn two-step verification off for %s (id %d, two-step %s)? Every open session of the account ends and the next sign-in needs the password alone.',
            $user->email,
            $user->id,
            $had,
        );

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Nothing changed: there is nobody to ask. Run it in a terminal to be asked, or add --force.');

                return self::FAILURE;
            }
            if (! $this->confirm($question, false)) {
                $this->warn('Nothing changed.');

                return self::FAILURE;
            }
        }

        DB::transaction(fn () => $reset($user));

        $this->info(sprintf(
            'Two-step verification for %s (id %d) is off: every open session has ended, and the next sign-in needs the account\'s password alone. It can be turned on again in Settings.',
            $user->email,
            $user->id,
        ));

        return self::SUCCESS;
    }
}
