<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\SessionWriter;
use App\Domain\Training\Payloads\Dates;
use App\Models\Activity;
use App\Models\Exercise;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The gym half of the demo season (mp:demo-seed), written after the import has made the season's
 * WeightTraining activities, through the app's own writers (SessionWriter, LibraryWriter), so it
 * is stored exactly as the app stores a session. Everything is invented: generic gym
 * movements and a plausible progression for the fictional runner of DemoSeason.
 *
 * - An exercise book with aliases in the account's language ("čučanj", "mrtvo", "zgibovi",
 *   "bugarski"...; "squat", "deads", "pull-ups"...).
 * - Every gym activity but the last gets a manual session, alternating two days: A = back squat
 *   (warm-ups, then 3 x 5 climbing from 70 to 95 kg), strict press, bodyweight pull-ups (null kg)
 *   and a plank in seconds; B = deadlift (90 to 125 kg), bench press (55 to 70 kg, never a
 *   single), weighted pull-ups, a Bulgarian split squat done per side ("2 x": reps per leg, the
 *   dumbbells' total weight) and a farmer's carry over a distance.
 * - The last B day has every kind of card of the exercises card on one activity of the last days:
 *   besides the above push-ups with the body's own weight, a plank and a band pull-apart.
 * - So that the Strength page has every state to show: the lifts climb all season (a rising line
 *   and records of the last weeks), while the strict press has slipped, a tenth under its best in
 *   every session of the last PRESS_SLIP_DAYS days (a falling line); the carry never changes (a
 *   level one); the front squat is done once, in the last A day; the last B day's bench press is
 *   a ladder of ten sets; and a Romanian deadlift belongs to the first months only, so the
 *   hamstrings were last trained long ago while the neck, the calves and others never were.
 * - Tested singles for the back squat and the deadlift, some fourteen weeks back, none for the
 *   bench press: one max card with a percentage table, one with the heaviest set and no table.
 * - The last gym activity carries a typed sentence still waiting to be processed (pending), and
 *   one standalone home session sits on a recent day without a gym activity.
 *
 * Seeded: the same seed and the same activities give the same sessions. Aliases, notes and the
 * typed sentence are in the account's language (DemoText: Serbian, or English from EN).
 */
final class DemoStrength
{
    /** catalogue id => [English name, Serbian gloss, metric, pattern, equipment, primary, secondary, aliases] */
    private const MOVEMENTS = [
        'Back_Squat' => ['Back Squat', 'zadnji čučanj', 'weight_reps', 'cucanj', 'barbell', ['quadriceps'], ['calves', 'glutes', 'hamstrings', 'lower back'], ['čučanj', 'čučanj sa šipkom']],
        'Barbell_Deadlift' => ['Barbell Deadlift', 'mrtvo dizanje', 'weight_reps', 'kuk', 'barbell', ['lower back'], ['forearms', 'glutes', 'hamstrings', 'quadriceps', 'traps'], ['mrtvo', 'mrtvo dizanje']],
        'Standing_Military_Press' => ['Standing Military Press', 'vojnički potisak', 'weight_reps', 'potisak', 'barbell', ['shoulders'], ['triceps'], ['potisak iznad glave', 'vojnički']],
        'Barbell_Bench_Press_-_Medium_Grip' => ['Barbell Bench Press - Medium Grip', 'bench press', 'weight_reps', 'potisak', 'barbell', ['chest'], ['shoulders', 'triceps'], ['bench', 'potisak sa klupe']],
        'Front_Squat_Clean_Grip' => ['Front Squat (Clean Grip)', 'prednji čučanj', 'weight_reps', 'cucanj', 'barbell', ['quadriceps'], ['abdominals', 'glutes', 'hamstrings'], ['prednji čučanj']],
        'Pullups' => ['Pullups', 'zgibovi', 'reps', 'vuca', 'body only', ['lats'], ['biceps', 'middle back'], ['zgibovi']],
        'Weighted_Pull_Ups' => ['Weighted Pull Ups', 'zgibovi sa tegom', 'weight_reps', 'vuca', 'other', ['lats'], ['biceps', 'middle back'], ['zgibovi sa tegom']],
        'Plank' => ['Plank', null, 'time', 'trup', 'body only', ['abdominals'], [], ['daska']],
        'Bulgarian_Split_Squat' => ['Bulgarian Split Squat', 'bugarski čučanj', 'weight_reps', 'cucanj', 'dumbbell', ['quadriceps'], ['glutes', 'hamstrings'], ['bugarski', 'bugarski čučanj']],
        'Farmers_Walk' => ['Farmer\'s Walk', 'farmerski hod', 'distance', 'ostalo', 'other', ['forearms'], ['abdominals', 'glutes', 'traps'], ['farmer', 'farmerski hod']],
        'Pushups' => ['Pushups', 'sklekovi', 'reps', 'potisak', 'body only', ['chest'], ['shoulders', 'triceps'], ['sklekovi']],
        'Band_Pull_Apart' => ['Band Pull Apart', null, 'weight_reps', 'vuca', 'bands', ['shoulders'], ['middle back', 'traps'], ['razvlačenje gume']],
        'Romanian_Deadlift' => ['Romanian Deadlift', 'rumunsko mrtvo dizanje', 'weight_reps', 'kuk', 'barbell', ['hamstrings'], ['calves', 'glutes', 'lower back'], ['rumunsko mrtvo']],
    ];

    /**
     * The strict press has been a tenth under its best for this many days: long enough for the
     * rolling best of its chart (six weeks) to have come down, short enough for the best to be
     * inside the twelve weeks the Strength page compares.
     */
    private const PRESS_SLIP_DAYS = 70;

    /** The Romanian deadlift was dropped this many days ago. */
    private const DROPPED_DAYS = 100;

    /** The singles were tested on the first gym day at most this many days back: before the windows the page compares. */
    private const TEST_DAYS = 98;

    /** Sets of the bench press ladder, 2.5 kg apart, the last one the day's weight. */
    private const LADDER_SETS = 10;

    /** The gym half's words in English (DemoText): aliases, notes, the typed sentence. */
    private const EN = [
        'čučanj' => 'squat',
        'čučanj sa šipkom' => 'barbell squat',
        'mrtvo' => 'deads',
        'mrtvo dizanje' => 'deadlift',
        'potisak iznad glave' => 'overhead press',
        'vojnički' => 'ohp',
        'bench' => 'bench',
        'potisak sa klupe' => 'bench press',
        'prednji čučanj' => 'front squat',
        'zgibovi' => 'pull-ups',
        'zgibovi sa tegom' => 'weighted pull-ups',
        'daska' => 'front plank',
        'bugarski' => 'bulgarian',
        'bugarski čučanj' => 'split squat',
        'farmer' => 'farmer',
        'farmerski hod' => 'farmer\'s carry',
        'rumunsko mrtvo' => 'rdl',
        'sklekovi' => 'push-ups',
        'razvlačenje gume' => 'band pull-aparts',
        "čučanj 3x5 92,5\nvojnički 3x5 45\nzgibovi 3x8\nplank 3x60 s" => "squat 3x5 92.5\nohp 3x5 45\npull-ups 3x8\nplank 3x60 s",
        'kod kuće' => 'at home',
        'bez tega' => 'bodyweight',
        'bučice, ukupno' => 'dumbbells, both together',
        'test' => 'test',
    ];

    private Randomizer $rng;

    private DemoText $text;

    /** The heaviest strict press before it slipped; null until one is done. */
    private ?float $pressBest = null;

    public function __construct(int $seed, private readonly CarbonImmutable $today)
    {
        $this->rng = new Randomizer(new Mt19937($seed + 7));
    }

    /** @return array{book: int, sessions: int, sets: int, maxes: int, pending: int, standalone: int} */
    public function seed(User $user): array
    {
        $this->text = new DemoText($user->locale, self::EN);
        $this->catalogue();

        return UserScope::actingAs($user, function () use ($user): array {
            $library = new LibraryWriter($user);
            foreach (self::MOVEMENTS as $slug => $m) {
                $library->createEntry(['exercise' => $slug, 'aliases' => array_map(fn (string $alias) => $this->t($alias), $m[7])]);
            }

            $writer = new SessionWriter($user);
            $today = $this->today->format('Y-m-d');
            $gyms = Activity::query()->where('sport_type', 'WeightTraining')->where('local_date', '<=', $today)
                ->orderBy('local_date')->orderBy('start_local')->get();
            $n = $gyms->count();
            $sessions = $sets = 0;
            // the last session with sets is index n - 2; days alternate, A on the even ones
            $lastA = $n - 2 - ($n % 2);
            $lastB = $n - 3 + ($n % 2);
            foreach ($gyms as $i => $gym) {
                if ($i === $n - 1) {
                    break;
                }
                $p = $n > 2 ? $i / ($n - 2) : 1.0;
                $age = Dates::diff($gym->local_date->format('Y-m-d'), $today);
                $exercises = $i % 2 === 0 ? $this->dayA($p, $age, $i === $lastA) : $this->dayB($p, $age, $i === $lastB);
                [$session] = $writer->createSession(['activity_id' => $gym->getKey(), 'exercises' => $exercises]);
                $sessions++;
                $sets += array_sum(array_map(fn ($e) => count($e['sets']), $exercises));
                unset($session);
            }

            $pending = 0;
            if ($n > 0) {
                $writer->createSession([
                    'activity_id' => $gyms->last()->getKey(),
                    'sentence' => $this->t("čučanj 3x5 92,5\nvojnički 3x5 45\nzgibovi 3x8\nplank 3x60 s"),
                ]);
                $pending = 1;
            }

            $standalone = 0;
            $gymDays = $gyms->map(fn (Activity $a) => $a->local_date->format('Y-m-d'))->flip();
            for ($back = 2; $back <= 12; $back++) {
                $day = $this->today->subDays($back)->format('Y-m-d');
                if ($gymDays->has($day)) {
                    continue;
                }
                $writer->createSession(['local_date' => $day, 'time' => '07:15', 'note' => $this->t('kod kuće'), 'exercises' => [
                    ['exercise' => 'Pullups', 'sets' => [['reps' => 8], ['reps' => 8], ['reps' => 6]]],
                    ['exercise' => 'Bulgarian_Split_Squat', 'note' => $this->t('bez tega'), 'sets' => [
                        ['reps' => 12, 'per_side' => true], ['reps' => 12, 'per_side' => true]]],
                    ['exercise' => 'Plank', 'sets' => [['seconds' => 60], ['seconds' => 45]]],
                ]]);
                $standalone = 1;
                $sessions++;
                $sets += 7;
                break;
            }

            $maxes = 0;
            if ($n > 4) {
                $testDay = $gyms->map(fn (Activity $a) => $a->local_date->format('Y-m-d'))
                    ->first(fn (string $day) => Dates::diff($day, $today) <= self::TEST_DAYS);
                $library->createMax(['exercise' => 'Back_Squat', 'local_date' => $testDay, 'weight_kg' => 110, 'note' => $this->t('test')]);
                $library->createMax(['exercise' => 'Barbell_Deadlift', 'local_date' => $testDay, 'weight_kg' => 140, 'note' => $this->t('test')]);
                $maxes = 2;
            }

            return ['book' => count(self::MOVEMENTS), 'sessions' => $sessions, 'sets' => $sets, 'maxes' => $maxes,
                'pending' => $pending, 'standalone' => $standalone];
        });
    }

    /**
     * @param  int  $age  days before today
     * @param  bool  $front  the one day with a front squat
     * @return list<array<string, mixed>>
     */
    private function dayA(float $p, int $age, bool $front): array
    {
        $squat = $this->kg(70 + 25 * $p);
        if ($age >= self::PRESS_SLIP_DAYS || $this->pressBest === null) {
            $press = $this->pressBest = $this->kg(35 + 10 * $p);
        } else {
            $press = $this->kg($this->pressBest * 0.9);
        }
        $out = [
            ['exercise' => 'Back_Squat', 'sets' => [
                ['reps' => 5, 'weight_kg' => $this->kg($squat * 0.5), 'kind' => 'warmup'],
                ['reps' => 3, 'weight_kg' => $this->kg($squat * 0.75), 'kind' => 'warmup'],
                ...$this->work(3, 5, $squat),
            ]],
            ['exercise' => 'Standing_Military_Press', 'sets' => $this->work(3, 5, $press)],
            ['exercise' => 'Pullups', 'sets' => array_map(fn ($r) => ['reps' => $r], $this->repsDown(3, 6 + (int) round(4 * $p)))],
            ['exercise' => 'Plank', 'sets' => $this->holds($p)],
        ];
        if ($front) {
            array_splice($out, 1, 0, [['exercise' => 'Front_Squat_Clean_Grip', 'sets' => $this->work(3, 5, $this->kg(50 + 15 * $p))]]);
        }

        return $out;
    }

    /**
     * @param  int  $age  days before today
     * @param  bool  $full  the one day with every kind of card: its bench press is a ladder of ten sets, and it ends with the body's own weight, a hold and a band
     * @return list<array<string, mixed>>
     */
    private function dayB(float $p, int $age, bool $full): array
    {
        $dead = $this->kg(90 + 35 * $p);
        $bench = $this->kg(55 + 15 * $p);
        $benchSets = $this->work(3, 5, $bench);
        if ($full) {
            $benchSets = array_map(fn (int $step) => ['reps' => 5, 'weight_kg' => $bench - 2.5 * $step], range(self::LADDER_SETS - 1, 0));
        }
        $out = [
            ['exercise' => 'Barbell_Deadlift', 'sets' => [
                ['reps' => 5, 'weight_kg' => $this->kg($dead * 0.6), 'kind' => 'warmup'],
                ...$this->work(3, 5, $dead),
            ]],
            ['exercise' => 'Barbell_Bench_Press_-_Medium_Grip', 'sets' => $benchSets],
            ['exercise' => 'Weighted_Pull_Ups', 'sets' => $this->work(3, 5, $this->kg(5 + 7.5 * $p))],
            ['exercise' => 'Bulgarian_Split_Squat', 'note' => $this->t('bučice, ukupno'), 'sets' => array_fill(0, 3,
                ['reps' => 8, 'weight_kg' => (float) (16 + 2 * (int) round(4 * $p)), 'per_side' => true])],
            ['exercise' => 'Farmers_Walk', 'sets' => array_fill(0, 2, ['distance_m' => 40, 'weight_kg' => 48.0])],
        ];
        if ($full) {
            $out[] = ['exercise' => 'Pushups', 'sets' => [['reps' => 15], ['reps' => 12], ['reps' => 12]]];
            $out[] = ['exercise' => 'Plank', 'sets' => $this->holds($p)];
            $out[] = ['exercise' => 'Band_Pull_Apart', 'sets' => array_fill(0, 3, ['reps' => 20])];
        }
        if ($age >= self::DROPPED_DAYS) {
            $out[] = ['exercise' => 'Romanian_Deadlift', 'sets' => array_fill(0, 3, ['reps' => 8, 'weight_kg' => $this->kg(50 + 20 * $p)])];
        }

        return $out;
    }

    /**
     * Working sets at one weight; now and then the last one a rep short. Never a single.
     *
     * @return list<array<string, mixed>>
     */
    private function work(int $sets, int $reps, float $kg): array
    {
        $out = array_fill(0, $sets, ['reps' => $reps, 'weight_kg' => $kg]);
        if ($this->rng->getInt(0, 3) === 0) {
            $out[$sets - 1]['reps'] = max(2, $reps - 1);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> three planks, longer as the season goes */
    private function holds(float $p): array
    {
        return array_fill(0, 3, ['seconds' => 45 + 5 * (int) round(6 * $p)]);
    }

    /** @return list<int> */
    private function repsDown(int $sets, int $reps): array
    {
        $out = [];
        for ($i = 0; $i < $sets; $i++) {
            $out[] = max(3, $reps - ($i === $sets - 1 ? $this->rng->getInt(0, 2) : 0));
        }

        return $out;
    }

    private function t(string $sr): string
    {
        return ($this->text)($sr);
    }

    private function kg(float $value): float
    {
        return max(2.5, round($value / 2.5) * 2.5);
    }

    /**
     * The catalogue rows the demo names exist on the server (free-exercise-db); a fresh database
     * (the tests) gets a generic row for any that is missing. An existing row is never changed.
     */
    private function catalogue(): void
    {
        foreach (self::MOVEMENTS as $slug => [$name, $sr, $metric, $pattern, $equipment, $primary, $secondary]) {
            Exercise::query()->firstOrCreate(['slug' => $slug], [
                'name_en' => $name, 'name_sr' => $sr, 'aliases' => [], 'category' => 'strength', 'equipment' => $equipment,
                'metric' => $metric, 'pattern' => $pattern, 'primary_muscles' => $primary, 'secondary_muscles' => $secondary,
                'source' => 'demo',
            ]);
        }
    }
}
