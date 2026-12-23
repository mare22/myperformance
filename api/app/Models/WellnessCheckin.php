<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Database\Factories\WellnessCheckinFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The morning check-in, one per user per local date. Likert items are 1-5 with 5 always good
 * (soreness 5 = none). Every field is nullable: unanswered is not 0, and nulls stay out of every
 * mean, baseline and correlation.
 */
class WellnessCheckin extends Model
{
    /** @use HasFactory<WellnessCheckinFactory> */
    use BelongsToUser, HasFactory;

    /** The five Likert items whose plain sum is the composite (5..25). */
    public const COMPOSITE = ['sleep_quality', 'fatigue', 'soreness', 'stress', 'mood'];

    public const FLAGS = ['sick', 'injured', 'travel', 'alcohol', 'altitude', 'heat'];

    public const SORENESS_SITES = ['calf', 'achilles', 'hamstring', 'quad', 'glute', 'hip', 'knee', 'shin', 'foot', 'ITB', 'back'];

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'local_date' => 'date:Y-m-d',
            'sleep_s' => 'integer',
            'sleep_quality' => 'integer',
            'fatigue' => 'integer',
            'soreness' => 'integer',
            'stress' => 'integer',
            'mood' => 'integer',
            'motivation' => 'integer',
            'resting_hr' => 'integer',
            'hrv_rmssd_ms' => 'float',
            'weight_kg' => 'float',
            'flags' => 'array',
            'soreness_sites' => 'array',
            'measured_keys' => 'array',
            'version' => 'integer',
        ];
    }

    /** The composite score, or null unless all five items are answered. */
    public function composite(): ?int
    {
        $values = array_map(fn (string $key) => $this->getAttribute($key), self::COMPOSITE);

        return in_array(null, $values, true) ? null : array_sum($values);
    }
}
