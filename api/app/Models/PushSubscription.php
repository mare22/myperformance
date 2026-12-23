<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\PushSubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One browser's Web Push subscription. The endpoint is unique across users (one browser profile,
 * one user); the client keys are encrypted at rest and never serialized.
 */
class PushSubscription extends Model
{
    /** @use HasFactory<PushSubscriptionFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $hidden = ['public_key', 'auth_token'];

    protected $attributes = [
        'content_encoding' => 'aes128gcm',
        'failure_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'public_key' => 'encrypted',
            'auth_token' => 'encrypted',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'failure_count' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
