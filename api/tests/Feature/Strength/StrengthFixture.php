<?php

namespace Tests\Feature\Strength;

use App\Domain\Strength\Payloads\SessionPayload;
use App\Domain\Strength\SessionWriter;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\Exercise;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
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

    /**
     * Two more catalogue rows, as the catalogue files them: a stretch (its own pattern) and a
     * rower (cardio by category, under a leg pattern like the lifts).
     *
     * @return array<string, Exercise>
     */
    public static function stretchAndCardio(): array
    {
        $rows = [
            ['Hamstring_Stretch', 'Hamstring Stretch', 'time', 'istezanje', 'stretching', null, ['hamstrings'], []],
            ['Rowing_Stationary', 'Rowing, Stationary', 'distance', 'noge', 'cardio', 'machine', ['quadriceps'], ['hamstrings', 'lower back']],
        ];
        $out = [];
        foreach ($rows as [$slug, $name, $metric, $pattern, $category, $equipment, $primary, $secondary]) {
            $out[$slug] = Exercise::query()->firstOrCreate(['slug' => $slug], [
                'name_en' => $name, 'name_sr' => null, 'aliases' => [], 'category' => $category, 'equipment' => $equipment,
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
     * A session written by the domain writer as the user: a `sentence` that waits to be
     * processed, or `exercises` with their sets; on a gym activity (`activity_id`) or on a day
     * (`local_date`).
     *
     * @param  array<string, mixed>  $input
     */
    public static function write(User $user, array $input): StrengthSession
    {
        return UserScope::actingAs($user, fn () => (new SessionWriter($user))->createSession($input)[0]);
    }

    /**
     * A session made of its sets on a day (or on a gym activity: `activity_id` in $extra).
     * `exercises` are [catalogue slug => list of sets].
     *
     * @param  array<string, list<array<string, mixed>>>  $exercises
     * @param  array<string, mixed>  $extra
     */
    public static function log(User $user, string $date, array $exercises, array $extra = []): StrengthSession
    {
        $lines = [];
        foreach ($exercises as $slug => $sets) {
            $lines[] = ['exercise' => $slug, 'sets' => $sets];
        }

        return self::write($user, $extra + ['exercises' => $lines] + (isset($extra['activity_id']) ? [] : ['local_date' => $date]));
    }

    /**
     * One session in full (SessionPayload), as its reader receives it.
     *
     * @return array<string, mixed>
     */
    public static function session(User $user, StrengthSession $session): array
    {
        return UserScope::actingAs($user, fn () => self::wire(SessionPayload::build(Context::for($user), $session->refresh())));
    }

    /**
     * Half a year in the gym for the Strength page's tests, the last session yesterday on a watch
     * activity at 18:30: a squat that rises to a record (five sessions), pull-ups that rise (last
     * done eight days ago), a plank done twice, a bench press done once (yesterday), a carry done
     * once 99 days ago and a press last done 199 days ago.
     *
     * @return array{last: StrengthSession, gym: Activity}
     */
    public static function history(User $user): array
    {
        $squat = fn (float $kg) => self::sets(3, 5, $kg);
        self::log($user, self::ago(199), ['Standing_Military_Press' => self::sets(3, 5, 40.0)]);
        self::log($user, self::ago(99), ['Farmers_Walk' => [['distance_m' => 40, 'weight_kg' => 48]]]);
        self::log($user, self::ago(69), ['Back_Squat' => $squat(100.0), 'Pullups' => self::sets(2, 8)]);
        self::log($user, self::ago(55), ['Back_Squat' => $squat(100.0), 'Pullups' => self::sets(2, 8)]);
        self::log($user, self::ago(27), ['Back_Squat' => $squat(102.5), 'Pullups' => self::sets(2, 10), 'Plank' => [['seconds' => 60]]]);
        self::log($user, self::ago(13), ['Back_Squat' => $squat(105.0), 'Pullups' => self::sets(2, 10)]);
        self::log($user, self::ago(8), ['Pullups' => self::sets(2, 10)]);
        $gym = self::gym($user, self::ago(1), '18:30');
        $last = self::log($user, self::ago(1), [
            'Back_Squat' => [
                ['reps' => 5, 'weight_kg' => 60, 'kind' => 'warmup'],
                ['reps' => 5, 'weight_kg' => 107.5], ['reps' => 5, 'weight_kg' => 107.5], ['reps' => 3, 'weight_kg' => 110],
            ],
            'Barbell_Bench_Press_-_Medium_Grip' => self::sets(3, 5, 80.0),
            'Plank' => [['seconds' => 75], ['seconds' => 60]],
        ], ['activity_id' => $gym->id, 'client_id' => self::uuid()]);

        return ['last' => $last, 'gym' => $gym];
    }

    /** The id of the user's book entry for a catalogue slug. */
    public static function entry(User $user, string $slug): int
    {
        return (int) UserExercise::forUser($user)->where('exercise_id', Exercise::query()->where('slug', $slug)->value('id'))->value('id');
    }

    /** The local date $days before TODAY. */
    public static function ago(int $days): string
    {
        return CarbonImmutable::parse(self::TODAY)->subDays($days)->format('Y-m-d');
    }

    /** @return list<array<string, mixed>> $times sets of $reps at $kg */
    public static function sets(int $times, int $reps, ?float $kg = null): array
    {
        return array_fill(0, $times, ['reps' => $reps] + ($kg === null ? [] : ['weight_kg' => $kg]));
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
