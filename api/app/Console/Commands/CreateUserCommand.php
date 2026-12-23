<?php

namespace App\Console\Commands;

use App\Actions\Users\CreateUser;
use App\Enums\Locale;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Creates the instance's account from the shell, with a password its owner chooses. The password
 * is never an argument (it would show in the process list and the shell history) and is never
 * printed: it comes from standard input, or from a hidden prompt asked twice.
 *
 *   printf '%s\n' "$password" | php artisan mp:user-create you@example.com --name=You --password-stdin
 *   php artisan mp:user-create you@example.com          (asks for the password, in a terminal)
 *   ... --locale=en --timezone=Europe/Paris             (the language and the time zone it starts
 *                                                       with: sr and UTC unless given; both are
 *                                                       changed later under Podešavanja)
 *
 * The app is one person's: once a real account exists this refuses to make another
 * (mp:user-reset-password and mp:user-reset-2fa are the ways back into the existing one). The
 * throwaway accounts of the browser checks are mp:e2e-user's and do not count.
 */
class CreateUserCommand extends Command
{
    /**
     * Where --password-stdin reads from: standard input unless a test points it at its own stream.
     *
     * @var resource|null
     */
    public static $stdin = null;

    protected $signature = 'mp:user-create
        {email : The account\'s email address (the login)}
        {--name= : Display name (default: the part of the email before the @)}
        {--locale= : Language of the app for this account, sr or en (default: sr)}
        {--timezone= : The time zone its days are counted in, e.g. Europe/Paris (default: UTC)}
        {--password-stdin : Read the password from standard input (its first line) instead of asking for it}';

    protected $description = 'Create the account with a password you choose (from standard input or a hidden prompt, never printed)';

    public function handle(CreateUser $createUser): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        if (E2eUserCommand::isThrowaway($email)) {
            $this->error('That address is shaped like a browser check\'s throwaway (e2e-...@example.com), which mp:e2e-user makes and deletes. Use your own address.');

            return self::FAILURE;
        }

        $existing = User::query()->orderBy('id')->pluck('email')
            ->first(fn (string $address) => ! E2eUserCommand::isThrowaway($address));

        if ($existing !== null) {
            $this->error(sprintf(
                'An account exists already (%s) and the app has one. To get back into it: mp:user-reset-password (a forgotten password), mp:user-reset-2fa (a lost authenticator).',
                $existing,
            ));

            return self::FAILURE;
        }

        $settings = ['locale' => $this->option('locale'), 'timezone' => $this->option('timezone')];
        // before the password is asked for: a mistyped option should not cost typing it twice
        $wrong = Validator::make($settings, CreateUser::settingRules())->errors();

        // an option given with nothing after it ("--locale=") is a mistake too, not "the default"
        $refused = false;
        if ($wrong->has('locale') || $settings['locale'] === '') {
            $this->error(sprintf('--locale is %s. Nothing created.', implode(' or ', Locale::values())));
            $refused = true;
        }
        if ($wrong->has('timezone') || $settings['timezone'] === '') {
            $this->error('--timezone is a time zone by its name, such as Europe/Paris, America/New_York or UTC. Nothing created.');
            $refused = true;
        }
        if ($refused || $wrong->isNotEmpty()) {
            return self::FAILURE;
        }

        $password = $this->password();

        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $user = $createUser(['email' => $email, 'name' => $this->option('name'), 'password' => $password] + $settings);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Created the account %s (id %d; language %s, time zone %s). Sign in with the password you chose.',
            $user->email, $user->id, $user->locale->value, $user->timezone,
        ));

        return self::SUCCESS;
    }

    /** The chosen password, or null (after saying why) when there is none to use. */
    private function password(): ?string
    {
        if ($this->option('password-stdin')) {
            // typed at a terminal the line would be echoed: the hidden prompt is for that
            if (self::$stdin === null && stream_isatty(STDIN)) {
                $this->error('--password-stdin reads a pipe. In a terminal, run the command without it and type the password at the prompt. Nothing created.');

                return null;
            }
            $line = fgets(self::$stdin ?? STDIN);
            $password = $line === false ? '' : rtrim($line, "\r\n");

            if ($password === '') {
                $this->error('--password-stdin: standard input was empty. Nothing created.');

                return null;
            }

            return $password;
        }

        if (! $this->input->isInteractive()) {
            $this->error('There is nobody to ask for the password: run it in a terminal, or pass the password on standard input with --password-stdin. Nothing created.');

            return null;
        }

        $password = (string) $this->secret('Password (not shown)');

        if ($password !== (string) $this->secret('The same password again')) {
            $this->error('The two passwords differ. Nothing created.');

            return null;
        }

        return $password;
    }
}
