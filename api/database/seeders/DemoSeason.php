<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Locale;
use App\Models\Activity;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\LifeEvent;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * A believable synthetic season for a throwaway account (mp:demo-seed): about six months of
 * running and the rest, written as an import snapshot (raw/activities, raw/streams .json.gz,
 * config/{profile,races,journal}.json, config/athlete.md, training_plan/*.md) so the real
 * importers (the training and plans groups of config/import.php) and the real derive turn
 * it into rows.
 *
 * Everything is invented: a fictional runner ("Nikola Primer"), routes on public paths around
 * Lake Bled (DemoRoutes), numbers from a seeded generator. The same seed and the same "today" give
 * the same files byte for byte. Dates are relative to today, so Danas and the last weeks always
 * have data: a 10 km race seven weeks ago, a half marathon six weeks ahead, and the plan that
 * leads to it (two weeks done, the rest ahead).
 *
 * Mix (about 150 in 182 days): easy runs, long runs, intervals, tempo runs, trail runs and hikes
 * with climb on Osojnica, treadmill runs without GPS, gym sessions (no distance), rides, walks, the
 * race; a sick week; missing check-in days and missing fields (missing is not zero).
 *
 * Its words are in the account's language (DemoText: Serbian, or English from EN); the numbers
 * are the same in both.
 */
final class DemoSeason
{
    public const PAST_RACE = 'demo-10k';

    /** The goal race's slug (in English 'demo-half-marathon': EN). */
    public const FUTURE_RACE = 'demo-polumaraton';

    public const C_RACE = 'demo-5k';

    public const TZ = 'Europe/Belgrade';

    private const HR_REST = 50;

    private const HR_MAX = 190;

    private const LTHR = 172;

    /** The season's words in English (DemoText): activity names, zones, races, journal, plan, life events. */
    private const EN = [
        // activities
        'Razgibavanje' => 'Shakeout',
        'Traka, lagano' => 'Treadmill, easy',
        'Jutarnje trčanje' => 'Morning run',
        'Večernje trčanje' => 'Evening run',
        'Dugo trčanje' => 'Long run',
        'Tempo :km km' => 'Tempo :km km',
        'Intervali :reps × :rep' => 'Intervals :reps × :rep',
        'Osojnica, staze' => 'Osojnica trails',
        'Šetnja po Osojnici' => 'Hike up Osojnica',
        'Šetnja' => 'Walk',
        'Vožnja oko jezera' => 'Ride round the lake',
        'Teretana' => 'Gym',
        'Demo 10K' => 'Demo 10K',
        'Demo 5K' => 'Demo 5K',
        'Demo polumaraton' => 'Demo Half Marathon',
        // the names a plan links by: the race's slug, the plan file's
        'demo-polumaraton' => 'demo-half-marathon',
        'demo-blok' => 'demo-block',
        // zones
        'Oporavak' => 'Recovery',
        'Aerobna' => 'Aerobic',
        'Izdržljivost' => 'Endurance',
        'Tempo' => 'Tempo',
        'Prag' => 'Threshold',
        'VO2max' => 'VO2max',
        // about, races, journal
        "## Ko sam\n\nNikola Primer je izmišljen trkač za proveru ekrana: sintetički podaci, ne pravi čovek.\n\n## Ciljevi\n\nPolumaraton za šest nedelja, ispod 1:38.\n" => "## About me\n\nNikola Primer is an invented runner for checking screens: synthetic data, not a real person.\n\n## Goals\n\nA half marathon in six weeks, under 1:38.\n",
        'Sintetički cilj.' => 'Synthetic goal.',
        'Sintetička trka za proveru brzine.' => 'A synthetic tune-up race to check speed.',
        'List, levi' => 'Left calf',
        'Sintetička beleška: zategnut list posle intervala.' => 'Synthetic note: tight calf after the intervals.',
        'Merenje' => 'Weigh-in',
        'Beleška' => 'Note',
        'Sintetička beleška.' => 'Synthetic note.',
        'Ahilova, desna' => 'Right Achilles',
        'Sintetička beleška: ukočeno ujutru, prođe posle zagrevanja.' => 'Synthetic note: stiff in the morning, eases off after the warm-up.',
        'Prehlada' => 'Cold',
        'Sintetička beleška: prehlada, nekoliko dana bez treninga.' => 'Synthetic note: a cold, a few days without training.',
        // the threads of the injuries and the cold
        'Zategao, boli na dodir.' => 'Tightened, sore to the touch.',
        'Osetim ga uzbrdo.' => 'I feel it uphill.',
        'Skoro ništa.' => 'Almost nothing.',
        'Pomogli su istezanje i dva lakša dana.' => 'Stretching and two easier days helped.',
        'Zateglo iznad pete.' => 'Tightened above the heel.',
        'Ukočeno ujutru, niz stepenice najgore.' => 'Stiff in the morning, worst going down the stairs.',
        'Osetim je, ali ne smeta.' => 'I feel it, but it does not get in the way.',
        'Samo prvih nekoliko koraka ujutru.' => 'Only the first few steps in the morning.',
        'Grlo grebe, curi nos.' => 'A scratchy throat and a runny nose.',
        'Najgori dan, ceo dan u krevetu.' => 'The worst day, in bed all day.',
        'Bolje, još kašljem.' => 'Better, still coughing.',
        'Prošlo posle četiri dana odmora.' => 'Gone after four days of rest.',
        // the plan
        'Demo blok do polumaratona' => 'Demo half marathon block',
        "## Cilj\n\nPolumaraton ispod 1:38. Dva kvalitetna treninga nedeljno, dugo trčanje subotom.\n\n## Šta ovaj plan žrtvuje\n\nDeo vožnji bicikla i duže planinarenje.\n\n# NEDELJE\n\n" => "## Goal\n\nA half marathon under 1:38. Two quality sessions a week, the long run on Saturdays.\n\n## What this plan gives up\n\nSome of the bike rides and the longer hikes.\n\n# WEEKS\n\n",
        'Gradi obim i održava brzinu.' => 'Builds volume and keeps the speed.',
        'Lakša nedelja: telo upija rad.' => 'An easier week: the body absorbs the work.',
        'Najteža nedelja bloka.' => 'The hardest week of the block.',
        'Manje obima, ista oštrina.' => 'Less volume, the same sharpness.',
        'Nedelja trke.' => 'Race week.',
        'Posle trke: lagano, bez brzine, telo se vraća.' => 'After the race: easy, no speed work, the body recovers.',
        'Gradnja' => 'Build',
        'Rasterećenje' => 'Deload',
        'Vrh' => 'Peak',
        'Smanjenje' => 'Taper',
        'Trka' => 'Race',
        'Odmor.' => 'Rest.',
        'Lagano. (Na putu - preskočeno.)' => 'Easy. (Travelling - skipped.)',
        'j.n' => 'j M', // the week's dates in its heading: 3.11 or 3 Nov
        "## NEDELJA %d — %s – %s · ~%d km · **%s**\n\n> %s\n\n" => "## WEEK %d — %s – %s · ~%d km · **%s**\n\n> %s\n\n",
        "| Datum | Sport | Doza | Load | Oznake | Trening |\n" => "| Date | Sport | Dose | Load | Tags | Session |\n",
        "# DODATAK\n\n## Napomene\n\nSintetički plan za proveru ekrana.\n" => "# APPENDIX\n\n## Notes\n\nA synthetic plan for checking screens.\n",
        'Lagano, na kraju 4 ubrzanja.' => 'Easy, 4 strides at the end.',
        'Lagano.' => 'Easy.',
        'Lagano (može traka).' => 'Easy (the treadmill is fine).',
        '**Dugo lagano :min min**, puls 125—145 — oko 10 km/h, pred kraj i sporije. Ravnomerno.' => '**Long easy run :min min**, HR 125—145 — about 10 km/h, slower towards the end. Keep it even.',
        '**Tempo: :reps min na pulsu 158—170**, između 2 min lagano. 15 min lagano pre, hlađenje.' => '**Tempo: :reps min at HR 158—170**, 2 min easy in between. 15 min easy before, then a cool-down.',
        'Intervali :reps × :rep, pauza kas.' => 'Intervals :reps × :rep, jog recovery.',
        'Staze na Osojnici.' => 'Trails on Osojnica.',
        'Šetnja po Osojnici.' => 'Hike up Osojnica.',
        'Šetnja.' => 'Walk.',
        'Vožnja, lagano.' => 'Ride, easy.',
        'Snaga.' => 'Strength.',
        'Trka 10 km.' => 'Race: 10 km.',
        'Trka: polumaraton.' => 'Race: half marathon.',
        // life events
        'Svadba (sintetička)' => 'Wedding (synthetic)',
        'Kasno leganje; dugo trčanje u nedelju.' => 'A late night; the long run on Sunday.',
        'Službeni put (sintetički)' => 'Work trip (synthetic)',
    ];

    private Randomizer $rng;

    private DemoActivity $sim;

    private DemoText $text;

    /** @var list<array<string, mixed>> what was simulated, oldest first */
    private array $done = [];

    private CarbonImmutable $start;

    private CarbonImmutable $pastRace;

    private CarbonImmutable $futureRace;

    private CarbonImmutable $planStart;

    private int $nextId;

    /** @var array<string, true> dates (Y-m-d) of the sick days */
    private array $sick = [];

    public function __construct(
        int $seed,
        /** The athlete's local today. */
        private readonly CarbonImmutable $today,
        private readonly int $days = 182,
        /** Leave the last N days' activities out ("the watch has not synced since"): the plan's unknown state. */
        private readonly int $unsyncedDays = 0,
        /** The language of its words: the account's (sr unless en). */
        Locale|string|null $locale = null,
    ) {
        if ($days < 56 || $days > 400) {
            throw new RuntimeException('days must be between 56 and 400');
        }
        if ($unsyncedDays < 0 || $unsyncedDays > 7) {
            throw new RuntimeException('unsynced days must be between 0 and 7');
        }
        $this->text = new DemoText($locale, self::EN);
        $this->rng = new Randomizer(new Mt19937($seed));
        $this->sim = new DemoActivity(new Randomizer(new Mt19937($seed + 1)), self::HR_REST, self::HR_MAX);
        $today = $today->setTimezone(self::TZ)->startOfDay();
        $this->start = $today->subDays($days - 1);
        $this->pastRace = $today->subDays(49)->previous(CarbonImmutable::SUNDAY);
        $this->futureRace = $today->addDays(42)->next(CarbonImmutable::SUNDAY);
        $this->planStart = $today->subDays(14)->startOfWeek(CarbonImmutable::MONDAY);
        $this->nextId = 17_000_000_000 + ($seed % 1000) * 1_000_000;
    }

    /**
     * Write the snapshot into $dir (which must not exist yet). Activities that would start after
     * $now are left out (they are still in the plan).
     *
     * @return array{activities: int, by_sport: array<string, int>, checkins: int, rpes: int, plan_weeks: int}
     */
    public function write(string $dir, CarbonImmutable $now): array
    {
        if (file_exists($dir)) {
            throw new RuntimeException('the snapshot folder exists already');
        }
        foreach (['raw/activities', 'raw/streams', 'config', 'training_plan'] as $sub) {
            File::ensureDirectoryExists($dir.'/'.$sub, 0770);
        }

        $weeks = $this->weeks();
        $this->pickSickDays($weeks);

        foreach ($weeks as $week) {
            foreach ($week['days'] as $date => $sessions) {
                foreach ($sessions as $session) {
                    $this->maybeRun($dir, $date, $session, $now);
                }
            }
        }

        $this->json($dir.'/raw/athlete.json', [
            'id' => 900001, 'resource_state' => 3, 'firstname' => 'Nikola', 'lastname' => 'Primer',
            'sex' => 'M', 'weight' => 72.5, 'city' => null, 'country' => null,
        ]);
        $this->json($dir.'/config/profile.json', $this->profile());
        file_put_contents($dir.'/config/athlete.md', $this->about());
        $this->json($dir.'/config/races.json', $this->races());
        $journal = $this->journal();
        $this->json($dir.'/config/journal.json', $journal);
        $planWeeks = array_values(array_filter($weeks, fn ($w) => $w['monday'] >= $this->planStart));
        file_put_contents($dir.'/training_plan/'.$this->planStart->format('Y-m-d').'_'.$this->t('demo-blok').'.md', $this->plan($planWeeks));

        $bySport = [];
        foreach ($this->done as $a) {
            $bySport[$a['sport']] = ($bySport[$a['sport']] ?? 0) + 1;
        }
        ksort($bySport);

        return [
            'activities' => count($this->done),
            'by_sport' => $bySport,
            'checkins' => count($journal['wellness']),
            'rpes' => count($journal['session_rpe']),
            'plan_weeks' => count($planWeeks),
        ];
    }

    /* ---- the season ---------------------------------------------------------------------- */

    /**
     * Weeks from the one holding the first day to the one holding the future race, each with its
     * kind and its sessions per date.
     *
     * @return list<array{monday: CarbonImmutable, kind: string, index: int, days: array<string, list<array<string, mixed>>>}>
     */
    private function weeks(): array
    {
        $weeks = [];
        $monday = $this->start->startOfWeek(CarbonImmutable::MONDAY);
        $futureMonday = $this->futureRace->startOfWeek(CarbonImmutable::MONDAY);
        $pastMonday = $this->pastRace->startOfWeek(CarbonImmutable::MONDAY);
        $i = 0;
        while ($monday <= $futureMonday) {
            $toFuture = (int) round($monday->diffInDays($futureMonday) / 7);
            $toPast = (int) round($monday->diffInDays($pastMonday, false) / 7);
            $kind = match (true) {
                $monday >= $this->planStart => match ($toFuture) {
                    0 => 'race', 1 => 'taper', 2 => 'peak', 4 => 'deload', default => 'build',
                },
                $toPast === 0 => 'race',
                $toPast === 1 => 'taper',
                $toPast < 0 && $toPast >= -2 => 'recovery',
                $toPast < 0 => 'base',
                $toPast <= 3 => 'peak',
                $toPast % 4 === 0 => 'deload',
                $toPast <= 9 => 'build',
                default => 'base',
            };
            $weeks[] = ['monday' => $monday, 'kind' => $kind, 'index' => $i, 'days' => $this->template($monday, $kind, $i)];
            $monday = $monday->addWeek();
            $i++;
        }
        // the season goes on past the race: a recovery week (all ahead, so nothing is simulated)
        $weeks[] = ['monday' => $monday, 'kind' => 'recovery', 'index' => $i, 'days' => $this->template($monday, 'recovery', $i)];

        // the plan's own story: a run skipped for a trip in its first week, a run done two days
        // late in its second (flex: "moved"), besides the first week's missed tempo run
        foreach ($weeks as &$week) {
            $nth = (int) round($this->planStart->diffInDays($week['monday'], false) / 7);
            $wednesday = $week['monday']->addDays(2)->format('Y-m-d');
            $friday = $week['monday']->addDays(4);
            foreach ($week['days'][$wednesday] ?? [] as $k => $session) {
                if (! in_array($session['type'], ['easy', 'treadmill'], true)) {
                    continue;
                }
                if ($nth === 0) {
                    $week['days'][$wednesday][$k]['skip'] = 'travel';
                } elseif ($nth === 1 && $friday <= $this->today) {
                    $week['days'][$wednesday][$k]['shift'] = 2;
                }
                break;
            }
        }
        unset($week);

        return $weeks;
    }

    /**
     * One week's sessions by kind. Distances in metres; the session's own pace is relative to the
     * threshold pace of that day (the runner gets a little fitter through the season).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function template(CarbonImmutable $monday, string $kind, int $index): array
    {
        $r = $this->rng;
        $day = fn (int $n) => $monday->addDays($n)->format('Y-m-d');
        $s = array_fill_keys(array_map($day, range(0, 6)), []);
        $v = match ($kind) {
            'deload' => 0.75, 'taper' => 0.65, 'recovery' => 0.6, 'peak' => 1.1, default => 1.0
        };
        $late = $monday >= $this->today->subDays(42);
        $trailWeek = $index % 3 === 1 && in_array($kind, ['base', 'build'], true);
        $summer = in_array((int) $monday->format('n'), [5, 6, 7, 8, 9], true);

        $easy = fn (float $km, bool $tread = false) => ['type' => $tread ? 'treadmill' : 'easy', 'km' => round($km * $v, 1)];
        $gym = ['type' => 'gym'];

        if ($kind === 'race') {
            $race = $monday->addDays(6)->format('Y-m-d') === $this->pastRace->format('Y-m-d') ? 'race10k' : 'raceHM';
            $s[$day(1)][] = ['type' => 'easy', 'km' => 6.0, 'strides' => true];
            $s[$day(3)][] = ['type' => 'easy', 'km' => 5.0];
            $s[$day(5)][] = ['type' => 'easy', 'km' => 3.0, 'name' => $this->t('Razgibavanje')];
            $s[$day(6)][] = ['type' => $race];

            return $s;
        }
        if ($kind === 'recovery') {
            $s[$day(1)][] = ['type' => 'walk', 'km' => 4.0];
            $s[$day(2)][] = $easy(6.0);
            $s[$day(3)][] = $gym;
            $s[$day(5)][] = $easy(9.0);
            $s[$day(6)][] = ['type' => 'ride', 'km' => 28.0];

            return $s;
        }
        if ($kind === 'taper') {
            $s[$day(1)][] = ['type' => 'intervals', 'reps' => 4, 'rep_m' => 1000];
            $s[$day(2)][] = $easy(7.0);
            $s[$day(3)][] = $gym;
            $s[$day(5)][] = ['type' => 'long', 'km' => 12.0];
            $s[$day(6)][] = $easy(6.0);

            return $s;
        }

        $tread = fn () => $late && $r->getInt(1, 10) <= 4;
        $s[$day(0)][] = $gym;
        if ($kind === 'base') {
            $s[$day(1)][] = $easy(8.0 + $r->getInt(0, 2));
            $s[$day(3)][] = $easy(8.0, $tread()) + ['strides' => true];
            $s[$day(4)][] = $gym;
        } else {
            $s[$day(1)][] = $kind === 'deload' ? $easy(7.0) + ['strides' => true]
                : ['type' => 'intervals'] + $this->pick([['reps' => 5, 'rep_m' => 1000], ['reps' => 6, 'rep_m' => 800], ['reps' => 3, 'rep_m' => 2000], ['reps' => 8, 'rep_m' => 400]]);
            $s[$day(2)][] = $easy(8.0, $tread());
            $s[$day(3)][] = $kind === 'deload' ? $gym : ['type' => 'tempo', 'km' => $kind === 'peak' ? 8.0 : 6.0];
        }
        $longKm = match ($kind) {
            'peak' => 21.0, 'deload' => 13.0,
            'build' => 17.0 + min(3, intdiv($index % 6, 2)),
            default => 14.0 + min(3, intdiv($index, 3)),
        };
        $s[$day(5)][] = $trailWeek ? ['type' => 'trail', 'km' => 12.0 + $r->getInt(0, 4)] : ['type' => 'long', 'km' => $longKm];
        $sunday = $r->getInt(1, 10);
        $s[$day(6)][] = match (true) {
            $summer && $sunday <= 2 && ! $trailWeek => ['type' => 'hike', 'km' => 9.5],
            $sunday <= 5 => ['type' => 'ride', 'km' => 24.0 + $r->getInt(0, 12)],
            default => $easy(6.0, $tread()),
        };
        // an easy walk on a rest day now and then
        foreach ([2, 4] as $rest) {
            if ($s[$day($rest)] === [] && $r->getInt(1, 10) <= 4) {
                $s[$day($rest)][] = ['type' => 'walk', 'km' => 3.0 + $r->getInt(0, 2)];
            }
        }

        return $s;
    }

    /** @param list<array<string, mixed>> $weeks */
    private function pickSickDays(array $weeks): void
    {
        $candidates = array_values(array_filter($weeks, fn ($w) => $w['kind'] === 'build' && $w['monday'] < $this->planStart && $w['monday'] > $this->start));
        if ($candidates === []) {
            return;
        }
        $week = $this->pick($candidates);
        for ($i = 2; $i <= 5; $i++) {
            $this->sick[$week['monday']->addDays($i)->format('Y-m-d')] = true;
        }
    }

    /**
     * Turn a planned session into an activity, unless it is outside the window, in the future,
     * on a sick day, or the one session of the plan that was missed.
     *
     * @param  array<string, mixed>  $session
     */
    private function maybeRun(string $dir, string $date, array $session, CarbonImmutable $now): void
    {
        if (($session['skip'] ?? null) !== null) {
            return; // skipped on purpose (the plan says why)
        }
        $day = CarbonImmutable::parse($date, self::TZ)->addDays((int) ($session['shift'] ?? 0));
        $date = $day->format('Y-m-d');
        if ($day < $this->start || $day > $this->today || isset($this->sick[$date])) {
            return;
        }
        if ($this->unsyncedDays > 0 && $day > $this->today->subDays($this->unsyncedDays)) {
            return; // not synced yet
        }
        // the plan's missed session: the tempo run of the first plan week
        if ($session['type'] === 'tempo' && $day >= $this->planStart && $day < $this->planStart->addWeek()) {
            return;
        }
        $spec = $this->spec($day, $session);
        if ($spec['start_local']->utc()->addHours(2) > $now->utc()) {
            // not finished and synced by now (later today): still ahead, as in the plan
            return;
        }
        $result = $this->sim->simulate($spec);
        $id = $spec['id'];
        $this->json($dir."/raw/activities/{$id}.json", $result['record']);
        file_put_contents($dir."/raw/streams/{$id}.json.gz", gzencode((string) json_encode($result['streams'], JSON_UNESCAPED_SLASHES), 6));
        $this->done[] = [
            'id' => $id, 'date' => $date, 'sport' => $spec['sport'], 'type' => $session['type'],
            'moving_s' => $result['moving_s'], 'distance_m' => $result['distance_m'],
        ];
    }

    /**
     * The simulator's input for one session.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function spec(CarbonImmutable $day, array $session): array
    {
        $r = $this->rng;
        $progress = max(0.0, min(1.0, $this->start->diffInDays($day) / max(1, $this->days)));
        $thresholdPace = 282.0 - 14.0 * $progress + $r->getFloat(-2.5, 2.5); // s/km, 4:42 -> 4:28
        $vt = 1000.0 / $thresholdPace;
        $pace = fn (float $factor) => 1000.0 / ($thresholdPace * $factor);
        $type = $session['type'];
        $weekday = (int) $day->format('N');
        $morning = $weekday <= 5 ? $r->getInt(1, 10) <= 6 : true;
        $hour = match ($type) {
            'gym' => 18, 'long', 'trail', 'hike' => 8, 'ride' => 10, 'walk' => 17,
            'race10k', 'raceHM' => 9,
            default => $morning ? 7 : 18,
        };
        $minute = in_array($type, ['race10k', 'raceHM'], true) ? 0 : $r->getInt(0, 3) * 15 + $r->getInt(0, 9);
        $start = $day->setTime($hour, $minute, $r->getInt(0, 59));

        $lake = DemoRoutes::lake();
        $spec = [
            'id' => $this->nextId += $r->getInt(3, 400),
            'start_local' => $start,
            'threshold_speed' => $vt,
            'route' => $lake,
            'route_start' => $this->pick([0.0, 0.0, 2300.0, 4650.0]),
            'direction' => $r->getInt(0, 1) === 1 ? 1 : -1,
            'hr_offset' => $r->getFloat(-3.0, 3.0),
            'stops' => $r->getInt(1, 10) <= 3 ? 1 : 0,
            'workout_type' => $this->pick([null, null, null, 0]),
            'perceived_exertion' => null,
            'laps' => 'km',
        ];

        $km = (float) ($session['km'] ?? 0);
        switch ($type) {
            case 'easy':
            case 'treadmill':
                $segments = [['dist' => $km * 1000 - ($session['strides'] ?? false ? 400 : 0), 'speed' => $pace(1.30)]];
                if ($session['strides'] ?? false) {
                    foreach (range(1, 4) as $_) {
                        $segments[] = ['dist' => 100, 'speed' => $pace(0.85)];
                        $segments[] = ['dur' => 45, 'speed' => $pace(1.6)];
                    }
                }
                $spec += ['sport' => 'Run', 'name' => $session['name'] ?? $this->t($type === 'treadmill' ? 'Traka, lagano' : ($start->hour < 12 ? 'Jutarnje trčanje' : 'Večernje trčanje')), 'segments' => $segments];
                if ($type === 'treadmill') {
                    $spec['route'] = null;
                    $spec['trainer'] = true;
                    $spec['hr_offset'] += 3.0;
                    $spec['stops'] = 0;
                }
                break;
            case 'long':
                $spec['sport'] = 'Run';
                $spec['name'] = $this->t('Dugo trčanje');
                $spec['workout_type'] = 2;
                $spec['segments'] = [['dist' => $km * 1000, 'speed' => $pace(1.33)]];
                break;
            case 'tempo':
                $spec['sport'] = 'Run';
                $spec['name'] = $this->t('Tempo :km km', [':km' => $this->num($km)]);
                $spec['workout_type'] = 3;
                $spec['laps'] = 'structured';
                $spec['segments'] = [
                    ['dist' => 2000, 'speed' => $pace(1.32), 'lap' => true],
                    ['dist' => $km * 1000, 'speed' => $pace(1.05), 'lap' => true],
                    ['dist' => 1500, 'speed' => $pace(1.38), 'lap' => true],
                ];
                break;
            case 'intervals':
                $reps = (int) $session['reps'];
                $rep = (int) $session['rep_m'];
                $factor = match ($rep) {
                    400 => 0.86, 800 => 0.9, 2000 => 0.97, default => 0.93
                };
                $segments = [['dist' => 2500, 'speed' => $pace(1.32), 'lap' => true]];
                for ($i = 0; $i < $reps; $i++) {
                    $segments[] = ['dist' => $rep, 'speed' => $pace($factor), 'lap' => true];
                    $segments[] = ['dur' => $rep >= 2000 ? 150 : ($rep <= 400 ? 75 : 120), 'speed' => $pace(1.6), 'lap' => true];
                }
                $segments[] = ['dist' => 2000, 'speed' => $pace(1.36), 'lap' => true];
                $spec['sport'] = 'Run';
                $spec['name'] = $this->t('Intervali :reps × :rep', [':reps' => $reps, ':rep' => $this->rep($rep)]);
                $spec['workout_type'] = 3;
                $spec['laps'] = 'structured';
                $spec['stops'] = 0;
                $spec['segments'] = $segments;
                break;
            case 'trail':
                $spec['sport'] = 'TrailRun';
                $spec['name'] = $this->t('Osojnica, staze');
                $spec['route'] = DemoRoutes::trail();
                $spec['route_start'] = 0.0;
                $spec['segments'] = [['dist' => $km * 1000, 'speed' => $pace(1.32)]];
                break;
            case 'hike':
                $spec['sport'] = 'Hike';
                $spec['name'] = $this->t('Šetnja po Osojnici');
                $spec['route'] = DemoRoutes::trail();
                $spec['route_start'] = 0.0;
                $spec['segments'] = [['dist' => $km * 1000, 'speed' => 1.2, 'intensity' => 0.42]];
                $spec['workout_type'] = null;
                break;
            case 'walk':
                $spec['sport'] = 'Walk';
                $spec['name'] = $this->t('Šetnja');
                $spec['segments'] = [['dist' => $km * 1000, 'speed' => 1.38, 'intensity' => 0.38]];
                $spec['workout_type'] = null;
                break;
            case 'ride':
                $spec['sport'] = 'Ride';
                $spec['name'] = $this->t('Vožnja oko jezera');
                $spec['segments'] = [['dist' => $km * 1000, 'speed' => 7.0 + $r->getFloat(-0.4, 0.6), 'intensity' => 0.62 + $r->getFloat(-0.05, 0.05)]];
                $spec['laps'] = '5km';
                $spec['workout_type'] = null;
                break;
            case 'gym':
                $sets = [];
                $sets[] = ['dur' => 600, 'speed' => 0.0, 'intensity' => 0.45];
                for ($i = 0; $i < 14; $i++) {
                    $sets[] = ['dur' => 40 + $r->getInt(0, 20), 'speed' => 0.0, 'intensity' => 0.68 + $r->getFloat(-0.05, 0.08)];
                    $sets[] = ['dur' => 90 + $r->getInt(0, 60), 'speed' => 0.0, 'intensity' => 0.3];
                }
                $spec['sport'] = 'WeightTraining';
                $spec['name'] = $this->t('Teretana');
                $spec['route'] = null;
                $spec['stops'] = 0;
                $spec['dt'] = 5;
                $spec['workout_type'] = null;
                $spec['segments'] = $sets;
                break;
            case 'race10k':
            case 'raceHM':
                $dist = $type === 'race10k' ? 10060.0 : 21190.0; // a measured course: GPS reads a little long
                $spec['sport'] = 'Run';
                $spec['name'] = $this->t($type === 'race10k' ? 'Demo 10K' : 'Demo polumaraton');
                $spec['workout_type'] = 1;
                $spec['stops'] = 0;
                $spec['route_start'] = 0.0;
                $spec['hr_offset'] = 2.0;
                $spec['perceived_exertion'] = 9.0;
                $spec['segments'] = [['dist' => $dist, 'speed' => $pace($type === 'race10k' ? 0.985 : 1.03)]];
                break;
            default:
                throw new RuntimeException("unknown session type {$type}");
        }

        return $spec;
    }

    /* ---- the other files ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function profile(): array
    {
        return [
            '_readme' => 'Synthetic demo athlete (mp:demo-seed).',
            'name' => 'Nikola Primer',
            'birth_date' => '1992-04-18',
            'birth_year' => 1992,
            'sex' => 'M',
            'height_cm' => 181,
            'weight_kg' => 72.5,
            'week_start' => 'monday',
            'timezone' => self::TZ,
            'display' => ['lang' => $this->text->locale, 'units' => 'metric'],
            'hr' => [
                'max' => self::HR_MAX,
                'resting' => self::HR_REST,
                'threshold' => self::LTHR,
                'basis' => 'explicit',
                '_source' => 'Synthetic.',
                'zones' => [
                    ['name' => 'Z1', 'label' => $this->t('Oporavak'), 'min' => 0, 'max' => 130],
                    ['name' => 'Z2', 'label' => $this->t('Aerobna'), 'min' => 130, 'max' => 150],
                    ['name' => 'Z3', 'label' => $this->t('Tempo'), 'min' => 150, 'max' => 163],
                    ['name' => 'Z4', 'label' => $this->t('Prag'), 'min' => 163, 'max' => 176],
                    ['name' => 'Z5', 'label' => $this->t('VO2max'), 'min' => 176, 'max' => null],
                ],
            ],
            'pace' => [
                'threshold_s_per_km' => 270,
                'basis' => 'threshold_speed',
                'use_gap' => true,
                '_source' => 'Synthetic.',
                'zones' => [
                    ['name' => 'P1', 'label' => $this->t('Oporavak'), 'fast_s_per_km' => 370.0, 'slow_s_per_km' => 99999.0, 'pct_threshold_speed' => [0, 73]],
                    ['name' => 'P2', 'label' => $this->t('Izdržljivost'), 'fast_s_per_km' => 315.0, 'slow_s_per_km' => 370.0, 'pct_threshold_speed' => [73, 86]],
                    ['name' => 'P3', 'label' => $this->t('Tempo'), 'fast_s_per_km' => 284.0, 'slow_s_per_km' => 315.0, 'pct_threshold_speed' => [86, 95]],
                    ['name' => 'P4', 'label' => $this->t('Prag'), 'fast_s_per_km' => 262.0, 'slow_s_per_km' => 284.0, 'pct_threshold_speed' => [95, 103]],
                    ['name' => 'P5', 'label' => $this->t('VO2max'), 'fast_s_per_km' => 0.0, 'slow_s_per_km' => 262.0, 'pct_threshold_speed' => [103, 130]],
                ],
            ],
            'nutrition' => ['base_kcal' => null, 'activity_factor' => 1.4],
        ];
    }

    private function about(): string
    {
        return $this->t("## Ko sam\n\nNikola Primer je izmišljen trkač za proveru ekrana: sintetički podaci, ne pravi čovek.\n\n"
            ."## Ciljevi\n\nPolumaraton za šest nedelja, ispod 1:38.\n");
    }

    /** @return array<string, mixed> */
    private function races(): array
    {
        $past = null;
        foreach ($this->done as $a) {
            if ($a['type'] === 'race10k') {
                $past = $a['id'];
            }
        }

        return [
            '_readme' => 'Synthetic.',
            'races' => [
                [
                    'id' => self::PAST_RACE, 'name' => $this->t('Demo 10K'), 'date' => $this->pastRace->format('Y-m-d'),
                    'start_time' => '09:00', 'sport_type' => 'Run', 'distance_km' => 10.0, 'elevation_gain_m' => 8,
                    'priority' => 'B', 'goal' => ['time' => '0:44:00', 'note' => $this->t('Sintetički cilj.')],
                    'status' => $past === null ? 'planned' : 'done', 'strava_activity_id' => $past, 'notes' => null,
                ],
                [
                    'id' => self::C_RACE, 'name' => $this->t('Demo 5K'), 'date' => $this->today->addDays(20)->next(CarbonImmutable::SATURDAY)->format('Y-m-d'),
                    'start_time' => '08:00', 'sport_type' => 'Run', 'distance_km' => 5.0, 'elevation_gain_m' => 12,
                    'priority' => 'C', 'goal' => ['time' => null, 'note' => $this->t('Sintetička trka za proveru brzine.')],
                    'status' => 'planned', 'strava_activity_id' => null, 'notes' => null,
                ],
                [
                    'id' => $this->t(self::FUTURE_RACE), 'name' => $this->t('Demo polumaraton'), 'date' => $this->futureRace->format('Y-m-d'),
                    'start_time' => '09:00', 'sport_type' => 'Run', 'distance_km' => 21.0975, 'elevation_gain_m' => 35,
                    'priority' => 'A', 'goal' => ['time' => '1:37:30', 'note' => $this->t('Sintetički cilj.')],
                    'status' => 'planned', 'strava_activity_id' => null, 'notes' => null,
                ],
            ],
        ];
    }

    /**
     * Check-ins on about seven of the last ten days in the last five weeks (some fields left
     * out), session ratings on about half of the sessions of the last ten weeks, and a few
     * journal entries: a calf injury that is over, the cold of the sick week, a note, two
     * weigh-ins and an Achilles that is still open. What was written under the two injuries and
     * the cold day by day is not in the file: seedThreads() writes it once they are rows.
     *
     * @return array{entries: list<array<string, mixed>>, wellness: list<array<string, mixed>>, session_rpe: list<array<string, mixed>>}
     */
    private function journal(): array
    {
        $r = $this->rng;
        $wellness = [];
        for ($i = 41; $i >= 0; $i--) {
            $date = $this->today->subDays($i);
            if ($r->getInt(1, 10) > 7 || isset($this->sick[$date->format('Y-m-d')])) {
                continue;
            }
            $row = [
                'date' => $date->format('Y-m-d'),
                'sleep_secs' => $r->getInt(390, 500) * 60,
                'sleep_quality' => $r->getInt(2, 5),
                'fatigue' => $r->getInt(2, 5),
                'soreness' => $r->getInt(2, 5),
                'stress' => $r->getInt(2, 5),
                'mood' => $r->getInt(3, 5),
                'resting_hr' => $r->getInt(47, 55),
                'hrv_rmssd' => round($r->getFloat(52, 74), 1),
            ];
            if ($r->getInt(1, 10) <= 3) {
                $row['weight_kg'] = round(72.5 + $r->getFloat(-0.8, 0.8), 1);
            }
            if ($r->getInt(1, 10) <= 2) {
                unset($row['hrv_rmssd']);
            }
            if ($r->getInt(1, 10) <= 1) {
                unset($row['sleep_secs'], $row['sleep_quality']);
            }
            $wellness[] = $row;
        }

        $rpe = [];
        $cutoff = $this->today->subDays(70)->format('Y-m-d');
        foreach ($this->done as $a) {
            if ($a['date'] < $cutoff || $r->getInt(1, 10) > 5) {
                continue;
            }
            $value = match ($a['type']) {
                'intervals' => $r->getInt(7, 8), 'tempo' => 6, 'long' => $r->getInt(4, 6), 'trail' => 6,
                'race10k', 'raceHM' => 9, 'gym' => $r->getInt(5, 7), 'ride', 'walk', 'hike' => $r->getInt(2, 3),
                default => $r->getInt(2, 4),
            };
            $rpe[] = ['activity_id' => $a['id'], 'rpe' => $value, 'scale' => 'cr10', 'date' => $a['date']];
        }

        $niggle = $this->today->subDays(60);
        $cold = $this->coldStart();

        return [
            '_readme' => 'Synthetic.',
            'entries' => [
                ['date' => $niggle->format('Y-m-d'), 'type' => 'injury', 'area' => 'calf', 'label' => $this->t('List, levi'), 'severity' => 2,
                    'note' => $this->t('Sintetička beleška: zategnut list posle intervala.'), 'resolved' => true,
                    'resolved_on' => $niggle->addDays(9)->format('Y-m-d'), 'affects_running' => true],
                ['date' => $cold->format('Y-m-d'), 'type' => 'illness', 'label' => $this->t('Prehlada'),
                    'note' => $this->t('Sintetička beleška: prehlada, nekoliko dana bez treninga.'), 'resolved' => true,
                    'resolved_on' => $cold->addDays(4)->format('Y-m-d')],
                ['date' => $this->today->subDays(20)->format('Y-m-d'), 'type' => 'weight', 'label' => $this->t('Merenje'), 'value' => 72.8, 'note' => null],
                ['date' => $this->today->subDays(9)->format('Y-m-d'), 'type' => 'note', 'label' => $this->t('Beleška'), 'note' => $this->t('Sintetička beleška.')],
                ['date' => $this->today->subDays(5)->format('Y-m-d'), 'type' => 'injury', 'area' => 'achilles', 'label' => $this->t('Ahilova, desna'),
                    'severity' => 2, 'note' => $this->t('Sintetička beleška: ukočeno ujutru, prođe posle zagrevanja.'), 'resolved' => false, 'affects_running' => false],
                ['date' => $this->today->subDays(3)->format('Y-m-d'), 'type' => 'weight', 'label' => $this->t('Merenje'), 'value' => 72.3, 'note' => null],
            ],
            'wellness' => $wellness,
            'session_rpe' => $rpe,
        ];
    }

    /**
     * The plan in the plan file's Markdown grammar: frontmatter, prose, and one ```plan
     * fence per week.
     *
     * @param  list<array<string, mixed>>  $weeks
     */
    private function plan(array $weeks): string
    {
        $last = $weeks[count($weeks) - 1]['monday'] ?? $this->futureRace->startOfWeek(CarbonImmutable::MONDAY);
        $end = max($this->futureRace, $last->addDays(6))->format('Y-m-d');
        $yesterday = $this->today->subDay()->format('Y-m-d');
        $title = $this->t('Demo blok do polumaratona');
        $md = "---\nplan: {$title}\nstart: {$this->planStart->format('Y-m-d')}\nend: {$end}\n"
            .'goal_race: '.$this->t(self::FUTURE_RACE)."\nstatus: active\nplan_format: 2\n---\n\n"
            ."# {$title}\n\n"
            .$this->t("## Cilj\n\nPolumaraton ispod 1:38. Dva kvalitetna treninga nedeljno, dugo trčanje subotom.\n\n"
                ."## Šta ovaj plan žrtvuje\n\nDeo vožnji bicikla i duže planinarenje.\n\n# NEDELJE\n\n");
        $purpose = array_map(fn (string $line) => $this->t($line), [
            'build' => 'Gradi obim i održava brzinu.', 'deload' => 'Lakša nedelja: telo upija rad.',
            'peak' => 'Najteža nedelja bloka.', 'taper' => 'Manje obima, ista oštrina.', 'race' => 'Nedelja trke.',
            'recovery' => 'Posle trke: lagano, bez brzine, telo se vraća.',
        ]);
        $label = array_map(fn (string $line) => $this->t($line),
            ['build' => 'Gradnja', 'deload' => 'Rasterećenje', 'peak' => 'Vrh', 'taper' => 'Smanjenje', 'race' => 'Trka', 'recovery' => 'Oporavak']);
        $rest = $this->t('Odmor.');
        foreach ($weeks as $n => $week) {
            $rows = [];
            $km = 0.0;
            $load = 0;
            foreach ($week['days'] as $date => $sessions) {
                if ($sessions === []) {
                    $rows[] = "| {$date} | Rest | - | 0 | - | {$rest} |";

                    continue;
                }
                foreach ($sessions as $s) {
                    [$sport, $dose, $l, $tags, $text, $dist] = $this->planRow($s);
                    $extra = [];
                    if (($s['skip'] ?? null) !== null) {
                        $extra[] = 'skip:'.$s['skip'];
                        $text = $this->t('Lagano. (Na putu - preskočeno.)');
                    }
                    if ($this->unsyncedDays > 0 && $date === $yesterday && $tags !== 'key' && $sport !== 'Rest') {
                        $extra[] = 'key'; // a key session has no flex: with the watch unsynced it reads unknown
                    }
                    if ($extra !== []) {
                        $tags = implode(', ', array_merge($tags === '-' ? [] : [$tags], $extra));
                    }
                    $km += $dist;
                    $load += is_int($l) ? $l : 0;
                    $rows[] = "| {$date} | {$sport} | {$dose} | ".(is_int($l) ? '~'.$l : '-')." | {$tags} | {$text} |";
                }
            }
            $first = $week['monday'];
            $last = $first->addDays(6);
            $kind = $week['kind'];
            $day = $this->t('j.n');
            $md .= sprintf($this->t("## NEDELJA %d — %s – %s · ~%d km · **%s**\n\n> %s\n\n"), $n + 1, $first->format($day), $last->format($day), (int) round($km), $label[$kind] ?? $label['build'], $purpose[$kind] ?? $purpose['build']);
            $md .= sprintf("```plan week=%d dates=%s..%s kind=%s load_target=%d-%d\n", $n + 1, $first->format('Y-m-d'), $last->format('Y-m-d'), $kind, (int) round($load * 0.9), (int) round($load * 1.1));
            $md .= $this->t("| Datum | Sport | Doza | Load | Oznake | Trening |\n").'|---|---|---|---|---|---|'."\n".implode("\n", $rows)."\n```\n\n";
        }

        return $md.$this->t("# DODATAK\n\n## Napomene\n\nSintetički plan za proveru ekrana.\n");
    }

    /**
     * @param  array<string, mixed>  $s
     * @return array{0: string, 1: string, 2: int|null, 3: string, 4: string, 5: float}
     */
    private function planRow(array $s): array
    {
        $km = (float) ($s['km'] ?? 0);

        return match ($s['type']) {
            'easy' => ['Run', $this->num($km).'km', (int) round($km * 6), '-', $this->t(($s['strides'] ?? false) ? 'Lagano, na kraju 4 ubrzanja.' : 'Lagano.'), $km],
            'treadmill' => ['Run', $this->num($km).'km', (int) round($km * 6), '-', $this->t('Lagano (može traka).'), $km],
            // the long run and the tempo are written the way real plans are, so the card reads them into
            // parts (Workout reads the Serbian phrasing; an English plan's card shows the name and the prose)
            'long' => ['Run', $this->num($km).'km', (int) round($km * 6.5), 'key', $this->t('**Dugo lagano :min min**, puls 125—145 — oko 10 km/h, pred kraj i sporije. Ravnomerno.', [':min' => (int) round($km * 6)]), $km],
            'tempo' => ['Run', $this->num($km + 3.5).'km', (int) round($km * 9 + 20), 'key', $this->t('**Tempo: :reps min na pulsu 158—170**, između 2 min lagano. 15 min lagano pre, hlađenje.', [':reps' => $km >= 8 ? '3 × 10' : '2 × 12']), $km + 3.5],
            'intervals' => ['Run', '10km', 75, 'key', $this->t('Intervali :reps × :rep, pauza kas.', [':reps' => $s['reps'], ':rep' => $this->rep((int) $s['rep_m'])]), 10.0],
            'trail' => ['TrailRun', $this->num($km).'km', (int) round($km * 8), 'key', $this->t('Staze na Osojnici.'), $km],
            'hike' => ['Hike', '-', null, '-', $this->t('Šetnja po Osojnici.'), 0.0],
            'walk' => ['Walk', '-', null, '-', $this->t('Šetnja.'), 0.0],
            'ride' => ['Ride', '60-90min', 50, '-', $this->t('Vožnja, lagano.'), 0.0],
            'gym' => ['WeightTraining', '-', null, 'strength:a', $this->t('Snaga.'), 0.0],
            'race10k' => ['Run', '10km', 95, 'key', $this->t('Trka 10 km.'), 10.0],
            'raceHM' => ['Run', '21.1km', 150, 'key', $this->t('Trka: polumaraton.'), 21.1],
            default => ['Run', '-', null, '-', '-', 0.0],
        };
    }

    /**
     * Two life events the season shows beside the plan (they are the app's own rows, not the
     * snapshot's): a wedding on a Saturday next week and a three-day work trip in about a month.
     *
     * @return int how many were written
     */
    public function seedLifeEvents(User $user): int
    {
        return UserScope::actingAs($user, function (): int {
            $wedding = $this->today->addDays(7)->next(CarbonImmutable::SATURDAY);
            $trip = $this->today->addDays(27)->next(CarbonImmutable::TUESDAY);
            foreach ([
                ['client_id' => 'demo-life-wedding', 'local_date' => $wedding->format('Y-m-d'), 'end_date' => null,
                    'title' => $this->t('Svadba (sintetička)'), 'kind' => 'event', 'note' => $this->t('Kasno leganje; dugo trčanje u nedelju.')],
                ['client_id' => 'demo-life-trip', 'local_date' => $trip->format('Y-m-d'), 'end_date' => $trip->addDays(2)->format('Y-m-d'),
                    'title' => $this->t('Službeni put (sintetički)'), 'kind' => 'travel', 'note' => null],
            ] as $row) {
                $event = new LifeEvent;
                $event->forceFill($row + ['version' => 1]);
                $event->save();
            }

            return 2;
        });
    }

    /**
     * The threads of the season's records (the app's own rows, not the snapshot's), with fixed
     * numbers: the open Achilles written about on most of its days (one day left out, none yet
     * today), the calf from its first day to the note it was closed with, and the cold from a
     * scratchy throat to a day at 0. A day's training is the value given here when the season has
     * an activity on that day, and the day's rest value when it has none. Each row is written
     * on the day it is about, so the open record has been quiet since yesterday, not since the
     * moment the season was seeded. The two injuries also get their side, which the journal file
     * has no field for.
     *
     * @return int how many rows were written
     */
    public function seedThreads(User $user): int
    {
        // [days after the entry's date, kind, rating, training on a day with an activity, on a day without, symptoms, note]
        $threads = [
            'calf' => [
                [0, 'log', 5, 'shortened', 'none', null, 'Zategao, boli na dodir.'],
                [1, 'log', 4, 'felt_it', 'none', null, null],
                [2, 'log', 4, 'felt_it', 'none', null, 'Osetim ga uzbrdo.'],
                [4, 'log', 3, 'felt_it', 'none', null, null],
                [6, 'log', 2, 'as_planned', 'none', null, 'Skoro ništa.'],
                [7, 'log', 1, 'as_planned', 'none', null, null],
                [8, 'log', 0, 'as_planned', 'none', null, null],
                [9, 'closed', null, null, null, null, 'Pomogli su istezanje i dva lakša dana.'],
            ],
            'achilles' => [
                [0, 'log', 4, 'shortened', 'none', null, 'Zateglo iznad pete.'],
                [1, 'log', 5, 'felt_it', 'none', null, 'Ukočeno ujutru, niz stepenice najgore.'],
                [2, 'log', 3, 'felt_it', 'none', null, 'Osetim je, ali ne smeta.'],
                [4, 'log', 2, 'as_planned', 'none', null, 'Samo prvih nekoliko koraka ujutru.'],
            ],
            'cold' => [
                [0, 'log', 5, 'felt_it', 'could_not', ['throat', 'nose'], 'Grlo grebe, curi nos.'],
                [1, 'log', 7, 'felt_it', 'could_not', ['fever', 'throat', 'fatigue'], 'Najgori dan, ceo dan u krevetu.'],
                [2, 'log', 4, 'felt_it', 'none', ['nose', 'cough'], null],
                [3, 'log', 2, 'felt_it', 'none', ['cough'], 'Bolje, još kašljem.'],
                [4, 'log', 0, 'as_planned', 'none', null, null],
                [4, 'closed', null, null, null, null, 'Prošlo posle četiri dana odmora.'],
            ],
        ];

        return UserScope::actingAs($user, function () use ($threads): int {
            $entries = [
                'calf' => JournalEntry::query()->where('type', 'injury')->where('area', 'calf')->first(),
                'achilles' => JournalEntry::query()->where('type', 'injury')->where('area', 'achilles')->first(),
                'cold' => JournalEntry::query()->where('type', 'illness')->first(),
            ];
            $trained = Activity::query()->pluck('local_date')->map(fn ($date) => $date->format('Y-m-d'))->flip();
            $sides = ['calf' => 'left', 'achilles' => 'right'];
            $written = 0;
            foreach ($threads as $key => $rows) {
                $entry = $entries[$key];
                if ($entry === null) {
                    continue;
                }
                if (isset($sides[$key])) {
                    $entry->forceFill(['side' => $sides[$key]])->save();
                }
                $start = $entry->local_date->toImmutable();
                foreach ($rows as $n => [$after, $kind, $rating, $onTraining, $onRest, $symptoms, $note]) {
                    $date = $start->addDays($after)->format('Y-m-d');
                    // written on the evening of the day it is about, as an athlete would
                    $evening = CarbonImmutable::parse($date.' 20:00:00', self::TZ)->setTimezone((string) config('app.timezone'));
                    $row = new JournalFollowup;
                    $row->forceFill([
                        'journal_entry_id' => $entry->getKey(), 'client_id' => "demo-thread-{$key}-".($n + 1), 'local_date' => $date,
                        'kind' => $kind, 'rating' => $rating, 'training' => $trained->has($date) ? $onTraining : $onRest,
                        'symptoms' => $symptoms, 'note' => $note === null ? null : $this->t($note), 'version' => 1,
                        'created_at' => $evening, 'updated_at' => $evening,
                    ]);
                    $row->save();
                    $written++;
                }
            }

            return $written;
        });
    }

    /* ---- helpers --------------------------------------------------------------------------- */

    /** The first day of the season's cold: the sick week's, or a fixed day when the season is too short to have one. */
    private function coldStart(): CarbonImmutable
    {
        $days = array_keys($this->sick);
        sort($days);

        return $days === [] ? $this->today->subDays(33) : CarbonImmutable::parse($days[0], self::TZ);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[$this->rng->getInt(0, count($items) - 1)];
    }

    private function num(float $x): string
    {
        return rtrim(rtrim(number_format($x, 1, '.', ''), '0'), '.');
    }

    /** A repetition's length as a title writes it: "2 km", "400 m". */
    private function rep(int $metres): string
    {
        return $metres >= 1000 ? ($metres / 1000).' km' : $metres.' m';
    }

    /** @param array<string, string|int|float> $with */
    private function t(string $sr, array $with = []): string
    {
        return ($this->text)($sr, $with);
    }

    private function json(string $path, mixed $data): void
    {
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
