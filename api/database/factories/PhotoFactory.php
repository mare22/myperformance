<?php

namespace Database\Factories;

use App\Models\Photo;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** A photo row only; no file is written. @extends Factory<Photo> */
class PhotoFactory extends Factory
{
    public function definition(): array
    {
        $day = fake()->dateTimeBetween('-30 days', 'now')->format('Y-m-d');

        return [
            'user_id' => User::factory(),
            'kind' => 'meal',
            'path' => "food/{$day}-".Str::lower(Str::random(8)).'.jpg',
            'mime' => 'image/jpeg',
            'bytes' => fake()->numberBetween(80_000, 400_000),
            'width' => 1600,
            'height' => 1200,
            'taken_on' => $day,
        ];
    }
}
