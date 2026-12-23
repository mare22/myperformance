<?php

namespace App\Models;

use App\Models\Concerns\SharedOrOwned;
use App\Models\Enums\FoodSource;
use Database\Factories\FoodPortionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Unit -> grams for one food ("kriska" of this bread = 38 g). Separate from composition because
 * it comes from the user's kitchen. A user's own portion may sit on a shared food.
 */
class FoodPortion extends Model
{
    /** @use HasFactory<FoodPortionFactory> */
    use HasFactory, SharedOrOwned;

    protected $guarded = ['id', 'user_id', 'source_rank'];

    protected $attributes = [
        'source' => 'estimate',
    ];

    protected function casts(): array
    {
        return [
            'grams' => 'float',
            'source' => FoodSource::class,
            'source_rank' => 'integer',
        ];
    }

    /** @return BelongsTo<Food, $this> */
    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }
}
