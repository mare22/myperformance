<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\ShoppingSource;
use Database\Factories\ShoppingListItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a shopping list, for a meal plan's week or free-standing. quantity null = unsaid. */
class ShoppingListItem extends Model
{
    /** @use HasFactory<ShoppingListItemFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected $attributes = [
        'source' => 'manual',
        'position' => 0,
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'position' => 'integer',
            'checked_at' => 'datetime',
            'source' => ShoppingSource::class,
        ];
    }

    /** @return BelongsTo<Food, $this> */
    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }
}
