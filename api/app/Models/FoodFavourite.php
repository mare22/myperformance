<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\FoodFavouriteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A food the user starred (their own or a shared one): offered first when they log. One row per
 * (user, food); the database refuses a star on another user's food (food_favourites_food_id_owner).
 */
class FoodFavourite extends Model
{
    /** @use HasFactory<FoodFavouriteFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    /** @return BelongsTo<Food, $this> */
    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }
}
