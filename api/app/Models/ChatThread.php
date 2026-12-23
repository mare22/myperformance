<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\ChatThreadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** One conversation with the user's AI. */
class ChatThread extends Model
{
    /** @use HasFactory<ChatThreadFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }
}
