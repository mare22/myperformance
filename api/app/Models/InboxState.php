<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\InboxClosure;
use Database\Factories\InboxStateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A Za upis question the user closed: saved (answered, even half) or skipped. What is open is
 * derived from the data on every read and never stored; deleting the row puts the question back.
 */
class InboxState extends Model
{
    /** @use HasFactory<InboxStateFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'state' => InboxClosure::class,
            'closed_at' => 'datetime',
        ];
    }

    public static function activityKey(int $activityId): string
    {
        return "activity/{$activityId}";
    }

    public static function checkinKey(string $localDate): string
    {
        return "checkin/{$localDate}";
    }
}
