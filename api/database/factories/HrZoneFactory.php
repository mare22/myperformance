<?php

namespace Database\Factories;

use App\Models\HrZone;
use App\Models\User;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One zone of a synthetic five-zone ladder. For a whole set:
 * HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($user)->create().
 *
 * @extends Factory<HrZone>
 */
class HrZoneFactory extends Factory
{
    use OwnedChild;

    /** [min, max) per zone; the top zone has no max. */
    public const LADDER = [[0, 127], [127, 158], [158, 173], [173, 189], [189, null]];

    public function definition(): array
    {
        $index = $this->next();

        return [
            'user_id' => User::factory(),
            'valid_from' => '2026-01-01',
            ...self::ladder($index),
        ];
    }

    /** @return array<string, mixed> */
    public static function ladder(int $index): array
    {
        [$min, $max] = self::LADDER[$index % 5];

        return ['zone_index' => $index, 'name' => 'Z'.($index % 5 + 1), 'label' => null, 'min_bpm' => $min, 'max_bpm' => $max];
    }
}
