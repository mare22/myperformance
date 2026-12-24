<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * Synthetic users only. The default user has two-factor off (what a freshly created account
 * looks like); withTwoFactor() gives one that turned it on. It has been through the first-run
 * setup, like an account in use; firstRun() gives one that has not.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /** Every factory user's password, in plain text, for tests. */
    public const PASSWORD = 'correct horse battery staple';

    /** A fixed base32 TOTP secret for withTwoFactor(); tests compute codes from it. */
    public const TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected static ?string $passwordHash = null;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$passwordHash ??= Hash::make(self::PASSWORD),
            'remember_token' => Str::random(10),
            'locale' => 'sr',
            // where the factories' activities happen, so a test's days are its user's days
            'timezone' => ActivityFactory::TIMEZONE,
            'week_start' => 'monday',
            'onboarded_at' => now(),
        ];
    }

    /** An account that has not been through the first-run setup yet: the app opens on it. */
    public function firstRun(): static
    {
        return $this->state(fn () => ['onboarded_at' => null]);
    }

    /**
     * Two-factor set up and confirmed, with the given recovery codes (eight generated ones by default).
     *
     * @param  list<string>|null  $recoveryCodes
     */
    public function withTwoFactor(?array $recoveryCodes = null): static
    {
        return $this->state(fn () => [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::TOTP_SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(
                $recoveryCodes ?? Collection::times(8, fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
