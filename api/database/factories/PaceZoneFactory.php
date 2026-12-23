<?php

namespace Database\Factories;

use App\Models\PaceZone;
use App\Models\User;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One zone of a synthetic five-zone pace ladder (s/km; null = open-ended).
 *
 * @extends Factory<PaceZone>
 */
class PaceZoneFactory extends Factory
{
    use OwnedChild;

    /** [fast, slow] per zone, slowest first. */
    public const LADDER = [[346.2, null], [310.3, 346.2], [284.2, 310.3], [264.7, 284.2], [null, 264.7]];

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
        [$fast, $slow] = self::LADDER[$index % 5];

        return ['zone_index' => $index, 'name' => 'P'.($index % 5 + 1), 'label' => null, 'fast_s_per_km' => $fast, 'slow_s_per_km' => $slow];
    }
}
