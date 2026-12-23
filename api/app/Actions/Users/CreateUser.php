<?php

namespace App\Actions\Users;

use App\Enums\Locale;
use App\Enums\WeekStart;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Creates the account of the person who runs the instance, with the password they chose (the same
 * rules as a password change). `mp:user-create` calls it; registration is off, so there is no way
 * in from the web. The new account has no two-factor yet.
 */
class CreateUser
{
    /**
     * @param  array{email: string, password: string, name?: string|null, locale?: string|null, timezone?: string|null, week_start?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function __invoke(array $input): User
    {
        $input['email'] = Str::lower(trim((string) ($input['email'] ?? '')));
        $input['name'] = trim((string) ($input['name'] ?? '')) ?: Str::before($input['email'], '@');

        $data = Validator::make($input, [
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::default()],
        ] + self::settingRules())->validate();

        $user = new User;
        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            // ?: and not ??: the validator lets an empty string through as "not given"
            'locale' => ($data['locale'] ?? null) ?: Locale::Sr->value,
            'timezone' => ($data['timezone'] ?? null) ?: User::DEFAULT_TIMEZONE,
            'week_start' => ($data['week_start'] ?? null) ?: WeekStart::Monday->value,
        ])->save();

        return $user->refresh();
    }

    /**
     * What the account's own settings may be; each is optional and has a default.
     *
     * @return array<string, list<mixed>>
     */
    public static function settingRules(): array
    {
        return [
            'locale' => ['nullable', Rule::enum(Locale::class)],
            'timezone' => ['nullable', User::TIMEZONE_RULE],
            'week_start' => ['nullable', Rule::enum(WeekStart::class)],
        ];
    }
}
