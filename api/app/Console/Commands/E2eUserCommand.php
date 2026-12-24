<?php

namespace App\Console\Commands;

use App\Actions\Users\GenerateTemporaryPassword;
use App\Console\Commands\Concerns\WritesSecretFile;
use App\Models\User;
use Database\Seeders\DemoSeason;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use RuntimeException;
use Throwable;

/**
 * Throwaway accounts for the browser checks. `./mp shots` needs one that is ready to sign in, with
 * two-factor confirmed and a permanent password, so a script signs in with the password and a TOTP
 * it computes. `./mp e2e` needs one as it is before its first sign-in (--setup): a temporary
 * password and no two-factor, so the check walks the setup itself. Both have been through the
 * first-run setup, so a check lands on the screen it asked for; --first-run makes one that has
 * not, for the check of that setup. The password and the TOTP secret go to files (mode 600),
 * never to the terminal.
 *
 *   php artisan mp:e2e-user create e2e-shots-x-1@example.com --password-file=/e2e/password.txt --totp-file=/e2e/totp.txt
 *   php artisan mp:e2e-user create e2e-1@example.com --setup --password-file=/e2e/password.txt
 *   php artisan mp:e2e-user create e2e-2@example.com --setup --first-run --password-file=/e2e/first-run.txt
 *   php artisan mp:e2e-user delete e2e-shots-x-1@example.com
 *   php artisan mp:e2e-user prune --older-than=120        throwaways left by a killed run
 *
 * Only addresses shaped like a throwaway (THROWAWAY: "e2e-...@example.com", a reserved domain no
 * real person has) are ever made or deleted here; user 1 never. Nothing else deletes an account.
 */
class E2eUserCommand extends Command
{
    use WritesSecretFile;

    /** What a throwaway's address looks like (lower case). */
    public const THROWAWAY = '/^e2e-[a-z0-9][a-z0-9.-]{0,120}@example\.com\z/';

    protected $signature = 'mp:e2e-user
        {action : create, delete or prune}
        {email? : The throwaway\'s address (e2e-...@example.com)}
        {--setup : create: an account before its first sign-in (a temporary password, no two-factor)}
        {--first-run : create: an account that has not been through the first-run setup (the app opens on it)}
        {--name= : create: display name (default "Nikola Primer")}
        {--locale=sr : create: sr or en}
        {--password-file= : create: where the password is written (mode 600, never overwritten)}
        {--totp-file= : create: where the TOTP secret (base32) is written (mode 600, never overwritten; not with --setup)}
        {--older-than=120 : prune: minutes since the throwaway was made}';

    protected $description = 'Create, delete or prune throwaway accounts for browser checks (never a real one)';

    public static function isThrowaway(?string $email): bool
    {
        return is_string($email) && preg_match(self::THROWAWAY, $email) === 1;
    }

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'create' => $this->create(),
            'delete' => $this->delete(),
            'prune' => $this->prune(),
            default => $this->fail('action must be create, delete or prune'),
        };
    }

    private function create(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! self::isThrowaway($email)) {
            $this->error('A throwaway address looks like e2e-<something>@example.com.');

            return self::FAILURE;
        }
        $setup = (bool) $this->option('setup');
        $files = [(string) $this->option('password-file'), ...($setup ? [] : [(string) $this->option('totp-file')])];
        if (in_array('', $files, true)) {
            $this->error($setup
                ? '--password-file is required: the temporary password is written there, never printed.'
                : '--password-file and --totp-file are required: the secrets are written there, never printed.');

            return self::FAILURE;
        }
        if ($setup && (string) $this->option('totp-file') !== '') {
            $this->error('--setup makes an account without two-factor: there is no TOTP secret to write (drop --totp-file).');

            return self::FAILURE;
        }
        try {
            foreach ($files as $file) {
                $this->assertSecretFileWritable($file);
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if (User::query()->where('email', $email)->exists()) {
            $this->error('That throwaway exists already.');

            return self::FAILURE;
        }
        $locale = (string) $this->option('locale');
        if (! in_array($locale, ['sr', 'en'], true)) {
            $this->error('--locale must be sr or en.');

            return self::FAILURE;
        }

        $password = app(GenerateTemporaryPassword::class)();
        $secret = $setup ? null : app(TwoFactorAuthenticationProvider::class)->generateSecretKey(
            (int) config('fortify-options.two-factor-authentication.secret-length', 32)
        );

        $user = new User;
        $user->forceFill([
            'name' => trim((string) $this->option('name')) ?: 'Nikola Primer',
            'email' => $email,
            'password' => $password,
            'temporary_password_expires_at' => $setup ? now()->addHours(User::TEMPORARY_PASSWORD_HOURS) : null,
            'locale' => $locale,
            // where the synthetic season happens, so its days are the account's days
            'timezone' => DemoSeason::TZ,
            'week_start' => 'monday',
            'onboarded_at' => $this->option('first-run') ? null : now(),
        ]);
        if ($secret !== null) {
            $user->forceFill([
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(
                    Collection::times(8, fn () => RecoveryCode::generate())->all()
                )),
                'two_factor_confirmed_at' => now(),
            ]);
        }
        $user->save();

        try {
            $this->writeSecretFile($files[0], $password);
            if ($secret !== null) {
                $this->writeSecretFile($files[1], $secret);
            }
        } catch (Throwable $e) {
            $user->delete();
            $this->error('Could not write the secret files, so the throwaway was not created: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($setup
            ? sprintf('Created throwaway %d as before its first sign-in; the temporary password is in the file given.', $user->id)
            : sprintf('Created throwaway %d; password and TOTP secret are in the files given.', $user->id));

        return self::SUCCESS;
    }

    private function delete(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! self::isThrowaway($email)) {
            $this->error('Only a throwaway (e2e-...@example.com) is deleted here.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->line('No such throwaway (nothing to delete).');

            return self::SUCCESS;
        }
        if ((int) $user->getKey() === 1) {
            $this->error('User 1 is never deleted here.');

            return self::FAILURE;
        }
        $this->remove($user);
        $this->info("Deleted throwaway {$user->id}.");

        return self::SUCCESS;
    }

    private function prune(): int
    {
        $minutes = (int) $this->option('older-than');
        if ($minutes < 10) {
            $this->error('--older-than must be at least 10 minutes (a run may still be using a younger one).');

            return self::FAILURE;
        }
        $stale = User::query()
            ->where('email', 'like', 'e2e-%@example.com')
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->whereKeyNot(1)
            ->get()
            ->filter(fn (User $u) => self::isThrowaway($u->email));
        foreach ($stale as $user) {
            $this->remove($user);
        }
        $this->line(sprintf('Pruned %d throwaway(s) older than %d minutes.', $stale->count(), $minutes));

        return self::SUCCESS;
    }

    private function remove(User $user): void
    {
        if ((int) $user->getKey() === 1 || ! self::isThrowaway($user->email)) {
            throw new RuntimeException('refusing to delete an account that is not a throwaway');
        }
        // Rows go by foreign-key cascade; the raw store and photos after the commit (User "deleted").
        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->delete();
        });
    }
}
