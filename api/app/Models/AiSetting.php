<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\AiProvider;
use Database\Factories\AiSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Whose credential the user's AI runs on: their own subscription token, their own API key, or
 * nothing. A user's AI never runs on another user's credential. The secret is encrypted at rest
 * and never serialized; secret_hint is what a screen may show: its last HINT_LENGTH characters,
 * set from the secret on every save and never written on its own (the database refuses more).
 */
class AiSetting extends Model
{
    /** @use HasFactory<AiSettingFactory> */
    use BelongsToUser, HasFactory;

    public const DEFAULT_MODEL = 'sonnet';

    public const DEFAULT_EFFORT = 'medium';

    /** How much of the secret secret_hint shows (ai_settings_secret_hint_check). */
    public const HINT_LENGTH = 4;

    protected $guarded = ['id', 'user_id', 'secret_hint'];

    protected $hidden = ['secret'];

    protected $attributes = [
        'provider' => 'disabled',
        'model' => self::DEFAULT_MODEL,
        'effort' => self::DEFAULT_EFFORT,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $setting): void {
            $secret = $setting->secret;
            // no hint on a secret so short that four characters would be a real part of it
            $setting->secret_hint = is_string($secret) && mb_strlen($secret) >= 16
                ? mb_substr($secret, -self::HINT_LENGTH) : null;
        });
    }

    protected function casts(): array
    {
        return [
            'provider' => AiProvider::class,
            'secret' => 'encrypted',
            'secret_updated_at' => 'datetime',
            'monthly_budget_usd' => 'decimal:2',
        ];
    }

    public function isEnabled(): bool
    {
        return $this->provider !== AiProvider::Disabled && $this->secret !== null;
    }
}
