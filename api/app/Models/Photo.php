<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Enums\PhotoKind;
use Database\Factories\PhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An uploaded picture (meal, recipe, food label, gym board). path is minted by the server and
 * never comes from a client; the file is served only to its owner. photoable is null between the
 * upload and the save of what it belongs to.
 */
class Photo extends Model
{
    /** @use HasFactory<PhotoFactory> */
    use BelongsToUser, HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'kind' => PhotoKind::class,
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'position' => 'integer',
            'taken_on' => 'date:Y-m-d',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function photoable(): MorphTo
    {
        return $this->morphTo();
    }
}
