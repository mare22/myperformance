<?php

namespace Tests\Feature\Strength;

use App\Models\Activity;
use App\Models\Exercise;
use App\Models\User;
use App\Models\UserExercise;
use Illuminate\Support\Str;

/**
 * Synthetic gym data for the strength API tests (nothing from a real account): a small catalogue
 * with the shapes that matter (a barbell main lift, a bodyweight pull, a hold, a carry, a one-leg
 * movement), users and gym activities. "Today" is pinned by the tests to Wednesday 2026-06-17
 * (Europe/Belgrade, Monday weeks).
 */
final class StrengthFixture
{
    public const TODAY = '2026-06-17';

    public const NOW_UTC = '2026-06-17 08:00:00';

    public static function user(array $attributes = []): User
    {
        return User::factory()->withTwoFactor()->create($attributes + ['timezone' => 'Europe/Belgrade', 'week_start' => 'monday', 'locale' => 'sr']);
    }

    /** The catalogue rows the tests name, by slug. */
    public static function catalogue(): array
    {
        $rows = [
            ['Back_Squat', 'Back Squat', 'zadnji čučanj', 'weight_reps', 'cucanj', 'barbell', ['quadriceps'], ['glutes', 'hamstrings'], []],
            ['Barbell_Deadlift', 'Barbell Deadlift', 'mrtvo dizanje', 'weight_reps', 'kuk', 'barbell', ['lower back'], ['glutes', 'hamstrings'], []],
            ['Barbell_Bench_Press_-_Medium_Grip', 'Barbell Bench Press - Medium Grip', 'bench press', 'weight_reps', 'potisak', 'barbell', ['chest'], ['shoulders', 'triceps'], []],
            ['Standing_Military_Press', 'Standing Military Press', 'vojnički potisak', 'weight_reps', 'potisak', 'barbell', ['shoulders'], ['triceps'], []],
            ['Pullups', 'Pullups', 'zgibovi', 'reps', 'vuca', 'body only', ['lats'], ['biceps', 'middle back'], []],
            ['Plank', 'Plank', null, 'time', 'trup', 'body only', ['abdominals'], [], []],
            ['Farmers_Walk', "Farmer's Walk", 'farmerski hod', 'distance', 'ostalo', 'other', ['forearms'], ['traps'], []],
            ['Bulgarian_Split_Squat', 'Bulgarian Split Squat', 'bugarski čučanj', 'weight_reps', 'cucanj', 'dumbbell', ['quadriceps'], ['glutes'], ['split squat']],
            ['Goblet_Squat', 'Goblet Squat', 'gobelet čučanj', 'weight_reps', 'cucanj', 'kettlebells', ['quadriceps'], ['glutes'], []],
        ];
        $out = [];
        foreach ($rows as [$slug, $name, $sr, $metric, $pattern, $equipment, $primary, $secondary, $aliases]) {
            $out[$slug] = Exercise::query()->firstOrCreate(['slug' => $slug], [
                'name_en' => $name, 'name_sr' => $sr, 'aliases' => $aliases, 'category' => 'strength', 'equipment' => $equipment,
                'metric' => $metric, 'pattern' => $pattern, 'primary_muscles' => $primary, 'secondary_muscles' => $secondary,
                'source' => 'synthetic',
            ]);
        }

        return $out;
    }

    /** A gym activity (WeightTraining by default) on a day, at a wall-clock time. */
    public static function gym(User $user, string $date, string $time = '18:00', array $attributes = []): Activity
    {
        return Activity::factory()->for($user)->gym()->on($date)->create($attributes + [
            'start_local' => "{$date} {$time}:00",
            'moving_time_s' => 3600, 'elapsed_time_s' => 3700, 'avg_hr' => 112.0, 'max_hr' => 150.0,
        ]);
    }

    /** A book entry wrapping a catalogue row, with the user's own words. */
    public static function book(User $user, Exercise $exercise, array $aliases = []): UserExercise
    {
        return UserExercise::factory()->for($user)->create([
            'exercise_id' => $exercise->getKey(), 'key' => $exercise->slug, 'name' => $exercise->name_en,
            'aliases' => $aliases, 'metric' => $exercise->metric, 'pattern' => $exercise->pattern, 'equipment' => $exercise->equipment,
            'primary_muscles' => null, 'secondary_muscles' => null,
        ]);
    }

    /**
     * A payload as a reader receives it: through JSON, so a whole kilogram is an integer.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function wire(array $payload): array
    {
        return json_decode((string) json_encode($payload), true, flags: JSON_THROW_ON_ERROR);
    }

    /** A uuid for client_id. */
    public static function uuid(): string
    {
        return (string) Str::uuid();
    }
}
