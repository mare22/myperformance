<?php

namespace App\Models;

use App\Enums\Locale;
use App\Enums\WeekStart;
use App\Support\UserFiles;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Locale $locale
 * @property string $timezone
 * @property WeekStart $week_start
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $temporary_password_expires_at
 * @property Carbon|null $onboarded_at
 * @property bool $morning_push_enabled
 * @property string $morning_push_time HH:MM, local
 * @property Carbon|null $morning_push_sent_on
 * @property list<string>|null $strength_pins the muscles pinned on the Strength page; null = not chosen yet
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, TwoFactorAuthenticatable;

    /** A new account's zone until its owner says where they live (./mp setup asks; Podešavanja changes it). */
    public const DEFAULT_TIMEZONE = 'UTC';

    /**
     * The validation rule for a time zone: every name PHP knows, the older spellings included
     * (a browser lists "Asia/Calcutta" and "Europe/Kiev", a machine may call itself "Etc/UTC").
     */
    public const TIMEZONE_RULE = 'timezone:all_with_bc';

    /** How long a generated temporary password keeps working before the user replaces it. */
    public const TEMPORARY_PASSWORD_HOURS = 72;

    /**
     * Only the profile is mass assignable. Password and 2FA are set on purpose
     * (forceFill) by the actions that own them.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'locale',
        'timezone',
        'week_start',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'locale' => 'sr',
        'timezone' => self::DEFAULT_TIMEZONE,
        'week_start' => 'monday',
    ];

    /**
     * Deleting a user deletes their rows by foreign-key cascade, and their files (raw Strava data
     * with GPS, photos) here, once the deletion has committed: every path that deletes a user,
     * whichever it is.
     */
    protected static function booted(): void
    {
        static::deleted(function (User $user): void {
            $id = (int) $user->getKey();
            DB::afterCommit(fn () => UserFiles::delete($id));
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'locale' => Locale::class,
            'week_start' => WeekStart::class,
            'two_factor_confirmed_at' => 'datetime',
            'temporary_password_expires_at' => 'datetime',
            'onboarded_at' => 'datetime',
            'morning_push_enabled' => 'boolean',
            'morning_push_sent_on' => 'date',
            'strength_pins' => 'array',
        ];
    }

    /** The password was generated from the console and has to be replaced (RequirePasswordChange). */
    public function hasTemporaryPassword(): bool
    {
        return $this->temporary_password_expires_at !== null;
    }

    /** A temporary password that was not replaced in time no longer signs in. */
    public function temporaryPasswordExpired(): bool
    {
        return $this->temporary_password_expires_at !== null && $this->temporary_password_expires_at->isPast();
    }

    /**
     * The first-run setup was finished or skipped; until then the app opens on it.
     *
     * New code is served before its migration has run, so a row can come without the column: that
     * account was in use before the setup existed, and counts as through it. A model made in this
     * request that never named the column is a new account, which is not.
     */
    public function isOnboarded(): bool
    {
        if (! array_key_exists('onboarded_at', $this->attributes)) {
            return $this->exists && ! $this->wasRecentlyCreated;
        }

        return $this->onboarded_at !== null;
    }

    /** A secret alone is not enough: 2FA counts once the user confirmed it with a code. */
    public function hasConfirmedTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /*
    | The user's data. These relations still go through each model's UserScope, so outside a
    | request wrap the work in UserScope::actingAs($user, ...) or use Model::forUser($user).
    */

    /** @return HasOne<AthleteProfile, $this> */
    public function athleteProfile(): HasOne
    {
        return $this->hasOne(AthleteProfile::class);
    }

    /** @return HasOne<SourceConnection, $this> the user's Strava connection (live or not) */
    public function stravaConnection(): HasOne
    {
        return $this->hasOne(SourceConnection::class)->where('provider', 'strava');
    }

    /** @return HasMany<Race, $this> */
    public function races(): HasMany
    {
        return $this->hasMany(Race::class);
    }

    /** @return HasMany<UserExercise, $this> */
    public function userExercises(): HasMany
    {
        return $this->hasMany(UserExercise::class);
    }

    /** @return HasMany<StrengthSession, $this> */
    public function strengthSessions(): HasMany
    {
        return $this->hasMany(StrengthSession::class);
    }

    /** @return HasMany<TrainingPlan, $this> */
    public function trainingPlans(): HasMany
    {
        return $this->hasMany(TrainingPlan::class);
    }

    /** @return HasMany<PushSubscription, $this> */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }
}
