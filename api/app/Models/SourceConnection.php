<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\SourceProvider;
use Database\Factories\SourceConnectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A user's link to an activity source: Strava (OAuth: `credential` is the
 * refresh token Strava rotates on every exchange) or Garmin (`credential` is the user's Personal
 * API key). One row per user and provider; at most one of a user's rows is live
 * (disconnected_at null), which the database enforces. Secrets are encrypted at rest and never
 * serialized. `external_account_id` is the provider's account: Strava's athlete id as digits,
 * Garmin's garmin_guid.
 */
class SourceConnection extends Model
{
    /** @use HasFactory<SourceConnectionFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['access_token', 'credential'];

    protected $attributes = [
        'provider' => 'strava',
    ];

    protected function casts(): array
    {
        return [
            'provider' => SourceProvider::class,
            'access_token' => 'encrypted',
            'credential' => 'encrypted',
            'expires_at' => 'datetime',
            'credential_expires_at' => 'datetime',
            'scopes' => 'array',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_error_at' => 'datetime',
            'token_refreshed_at' => 'datetime',
            'import_from' => 'datetime',
            'paused_until' => 'datetime',
            'failures' => 'integer',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeStrava(Builder $query): void
    {
        $query->where('provider', SourceProvider::Strava->value);
    }

    /** @param  Builder<self>  $query */
    public function scopeGarmin(Builder $query): void
    {
        $query->where('provider', SourceProvider::Garmin->value);
    }

    /** @param  Builder<self>  $query */
    public function scopeLive(Builder $query): void
    {
        $query->whereNotNull('credential')->whereNull('disconnected_at');
    }

    /** Connected: a credential on file and not disconnected (a broken one is still connected until replaced). */
    public function isLive(): bool
    {
        return $this->credential !== null && $this->disconnected_at === null;
    }
}
