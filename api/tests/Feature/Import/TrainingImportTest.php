<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportRunner;
use App\Domain\Import\Training\RawStore;
use App\Domain\Training\Derive\Deriver;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityStream;
use App\Models\ActivityZoneTime;
use App\Models\AthleteProfile;
use App\Models\BestEffort;
use App\Models\DailyLoad;
use App\Models\Enums\SyncStatus;
use App\Models\HrZone;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\Lap;
use App\Models\PaceZone;
use App\Models\Race;
use App\Models\Scopes\UserScope;
use App\Models\SessionRpe;
use App\Models\Split;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

/*
| The training and wellness importers (what mp:demo-seed runs), against the synthetic snapshot in
| TrainingFixture/ (copied to a temporary folder per test, streams gzipped there).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/mp-training-import-'.bin2hex(random_bytes(6));
    $this->snapshot = $this->tmp.'/snapshot';
    $this->raw = $this->tmp.'/raw';
    File::copyDirectory(__DIR__.'/TrainingFixture', $this->snapshot);
    foreach (glob($this->snapshot.'/raw/streams/*.json') as $json) {
        trainingFixtureGzip($json);
    }
    config(['import.raw_root' => $this->raw]);
    $this->user = User::factory()->create();
});

afterEach(function () {
    File::deleteDirectory($this->tmp);
});

function trainingFixtureGzip(string $json): void
{
    file_put_contents($json.'.gz', gzencode((string) file_get_contents($json)));
    unlink($json);
}

/**
 * Run the training importers directly; returns table => kind => count across the reports.
 *
 * @return array<string, array<string, int>>
 */
function trainingImport(User $user, array $only = ['training']): array
{
    $import = app(ImportRunner::class);
    $context = new ImportContext(test()->snapshot, config('import.raw_root'));
    $result = $import->run($user, $context, $import->resolve($only));

    $counts = [];
    foreach ($result['reports'] as $report) {
        expect($report->error())->toBeNull();
        foreach ($report->counts() as $table => $kinds) {
            $counts[$table] = $kinds;
        }
    }

    return $counts;
}

/** Forget the checksums of the user's activities, so the next import reads every file again. */
function trainingForgetChecksums(User $user): void
{
    Activity::forUser($user)->toBase()->update(['raw_sha256' => null]);
}

/** Rewrite a fixture JSON file in the temporary snapshot. */
function trainingFixtureEdit(string $path, Closure $edit): void
{
    $data = json_decode((string) file_get_contents($path), true);
    file_put_contents($path, json_encode($edit($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function trainingActivity(User $user, int $stravaId): Activity
{
    return Activity::forUser($user)->where('strava_id', $stravaId)->firstOrFail();
}

it('imports activities with the snapshot\'s meaning of a stored zero', function () {
    $counts = trainingImport($this->user);

    expect($counts['activities'])->toMatchArray(['created' => 4, 'updated' => 0])
        ->and($counts['laps']['created'])->toBe(3)
        ->and($counts['splits']['created'])->toBe(3)
        ->and($counts['best_efforts']['created'])->toBe(2)
        ->and($counts['activity_streams'])->toMatchArray(['created' => 2, 'skipped' => 1]);

    // An outdoor run, all of it.
    $run = trainingActivity($this->user, 1001);
    expect($run->sport_type)->toBe('Run')
        ->and($run->workout_type)->toBeNull()
        ->and($run->distance_m)->toBe(3000.0)
        ->and($run->elevation_gain_m)->toBe(21.4)
        ->and($run->timezone)->toBe('Europe/Belgrade')
        ->and($run->utc_offset_s)->toBe(3600)
        ->and($run->local_date->format('Y-m-d'))->toBe('2026-03-02')
        ->and($run->start_local->format('Y-m-d H:i:s'))->toBe('2026-03-02 07:00:00')
        ->and($run->start_utc->utc()->format('Y-m-d H:i:s'))->toBe('2026-03-02 06:00:00')
        ->and($run->has_gps)->toBeTrue()
        ->and($run->calories)->toBe(210.0)
        ->and($run->detail_synced_at)->not->toBeNull()
        ->and($run->streams_available)->toBeTrue()
        ->and($run->streams_synced_at->utc()->format('Y-m-d H:i'))->toBe('2026-03-02 08:06')
        ->and($run->raw_path)->toBe('activities/1001.json')
        ->and($run->raw_sha256)->toBe(hash_file('sha256', $this->snapshot.'/raw/activities/1001.json'));

    // Raw stays the source of truth: the same bytes in the user's raw store.
    expect(file_get_contents($this->raw."/{$this->user->id}/activities/1001.json"))
        ->toBe(file_get_contents($this->snapshot.'/raw/activities/1001.json'))
        ->and(RawStore::activity($run)['summary']['id'])->toBe(1001);

    $laps = Lap::forUser($this->user)->where('activity_id', $run->id)->orderBy('lap_index')->get();
    expect($laps->pluck('lap_index')->all())->toBe([1, 2])
        ->and($laps[0]->strava_lap_id)->toBe(51)
        ->and($laps[0]->distance_m)->toBe(2000.0)
        ->and($laps[1]->start_local->format('H:i:s'))->toBe('07:12:00');
    $splits = Split::forUser($this->user)->where('activity_id', $run->id)->orderBy('split_index')->get();
    expect($splits->pluck('split_index')->all())->toBe([1, 2, 3])
        ->and($splits[1]->avg_gap_speed_mps)->toBe(2.75)
        ->and($splits[2]->elevation_difference_m)->toBe(0.0);
    $efforts = BestEffort::forUser($this->user)->where('activity_id', $run->id)->orderBy('effort_index')->get();
    expect($efforts->pluck('name')->all())->toBe(['400m', '1K'])
        ->and($efforts[0]->pr_rank)->toBeNull()
        ->and($efforts[1]->pr_rank)->toBe(2);

    $stream = ActivityStream::forUser($this->user)->where('activity_id', $run->id)->firstOrFail();
    expect($stream->keys)->toBe(['altitude', 'distance', 'heartrate', 'latlng', 'time'])
        ->and($stream->sample_count)->toBe(10)
        ->and($stream->is_empty)->toBeFalse()
        ->and($stream->path)->toBe('streams/1001.json.gz')
        ->and($stream->bytes)->toBe(filesize($this->snapshot.'/raw/streams/1001.json.gz'));
    expect(UserScope::actingAs($this->user, fn () => RawStore::streams($run->fresh())['heartrate']))->toHaveCount(10);

    // A gym session: Strava's 0.0 distance and 0 m climb measured nothing.
    $gym = trainingActivity($this->user, 1002);
    expect($gym->distance_m)->toBeNull()
        ->and($gym->elevation_gain_m)->toBeNull()
        ->and($gym->avg_speed_mps)->toBeNull()
        ->and($gym->elev_high_m)->toBeNull()
        ->and($gym->workout_type)->toBeNull()
        ->and($gym->streams_available)->toBeFalse();
    $gymLap = Lap::forUser($this->user)->where('activity_id', $gym->id)->firstOrFail();
    expect($gymLap->distance_m)->toBeNull()->and($gymLap->avg_speed_mps)->toBeNull()->and($gymLap->elevation_gain_m)->toBeNull();
    expect(ActivityStream::forUser($this->user)->where('activity_id', $gym->id)->value('is_empty'))->toBeTrue();

    // A treadmill run abroad: its own wall clock decides the date; workout_type 0 stays 0; the
    // 0/0 altitude pair and the indoor 0 m climb are not measurements.
    $treadmill = trainingActivity($this->user, 1003);
    expect($treadmill->local_date->format('Y-m-d'))->toBe('2026-03-03')
        ->and($treadmill->start_utc->utc()->format('Y-m-d'))->toBe('2026-03-04')
        ->and($treadmill->timezone)->toBe('America/New_York')
        ->and($treadmill->utc_offset_s)->toBe(-18000)
        ->and($treadmill->workout_type)->toBe(0)
        ->and($treadmill->distance_m)->toBe(5000.0)
        ->and($treadmill->elevation_gain_m)->toBeNull()
        ->and($treadmill->elev_high_m)->toBeNull()
        ->and($treadmill->streams_available)->toBeNull();

    // A flat outdoor race with an altitude: 0 m is a measurement. No detail fetch: no children.
    $race = trainingActivity($this->user, 1004);
    expect($race->elevation_gain_m)->toBe(0.0)
        ->and($race->workout_type)->toBe(Activity::WORKOUT_RACE)
        ->and($race->detail_synced_at)->toBeNull()
        ->and(Lap::forUser($this->user)->where('activity_id', $race->id)->count())->toBe(0);
});

it('imports the profile, zones, races and the journal', function () {
    trainingImport($this->user);

    $profile = AthleteProfile::forUser($this->user)->firstOrFail();
    expect($profile->max_hr)->toBe(190)
        ->and($profile->resting_hr)->toBe(50)
        ->and($profile->lthr)->toBe(170)
        ->and($profile->threshold_pace_s_per_km)->toBe(280.0)
        ->and($profile->pace_use_gap)->toBeTrue()
        ->and($profile->sex)->toBe('M')
        ->and($profile->birthdate->format('Y-m-d'))->toBe('1990-01-01')
        ->and($profile->about_md)->toBe(file_get_contents($this->snapshot.'/config/athlete.md'))
        ->and($profile->about_version)->toBe(1);
    expect(file_exists($this->raw."/{$this->user->id}/athlete.json"))->toBeTrue();

    // One set, dated on the first activity, so every activity is judged by it.
    $hr = HrZone::forUser($this->user)->orderBy('zone_index')->get();
    expect($hr)->toHaveCount(5)
        ->and($hr->pluck('valid_from')->map->format('Y-m-d')->unique()->all())->toBe(['2026-03-02'])
        ->and($hr[0]->min_bpm)->toBe(0)
        ->and($hr[4]->max_bpm)->toBeNull();
    $pace = PaceZone::forUser($this->user)->orderBy('zone_index')->get();
    expect($pace)->toHaveCount(3)
        ->and($pace[0]->slow_s_per_km)->toBeNull()
        ->and($pace[0]->fast_s_per_km)->toBe(358.9)
        ->and($pace[2]->fast_s_per_km)->toBeNull()
        ->and($pace[2]->slow_s_per_km)->toBe(300.0)
        ->and($pace[1]->pct_threshold_speed_min)->toBe(78.0);

    $races = Race::forUser($this->user)->orderBy('local_date')->get();
    expect($races)->toHaveCount(2)
        ->and($races[0]->slug)->toBe('synthetic-10k')
        ->and($races[0]->distance_m)->toBe(10000.0)
        ->and($races[0]->goal_time_s)->toBe(2700)
        ->and($races[0]->start_time)->toBe('09:00:00')
        ->and($races[0]->activity_id)->toBe(trainingActivity($this->user, 1004)->id)
        ->and($races[0]->status->value)->toBe('done')
        ->and($races[1]->format->value)->toBe('backyard')
        ->and($races[1]->local_date->format('Y-m-d'))->toBe('2026-09-12')
        ->and($races[1]->hasPredictableFinish())->toBeFalse()
        ->and($races[1]->lap_distance_m)->toBe(6706.0)
        ->and($races[1]->goal_laps)->toBe(12)
        ->and($races[1]->goal_time_s)->toBeNull();

    $checkins = WellnessCheckin::forUser($this->user)->orderBy('local_date')->get();
    expect($checkins)->toHaveCount(2)
        ->and($checkins[0]->sleep_s)->toBe(27000)
        ->and($checkins[0]->hrv_rmssd_ms)->toBe(61.5)
        ->and($checkins[0]->flags)->toBe(['alcohol' => false])
        ->and($checkins[0]->soreness_sites)->toBe(['calf'])
        ->and($checkins[0]->composite())->toBe(19)
        ->and($checkins[1]->mood)->toBeNull() // 7 is off the 1-5 scale: dropped, never clamped
        ->and($checkins[1]->sleep_s)->toBeNull()
        ->and($checkins[1]->flags)->toBe(['alcohol' => true]);

    $rpes = SessionRpe::forUser($this->user)->orderBy('local_date')->get();
    expect($rpes)->toHaveCount(2)
        ->and($rpes[0]->activity_id)->toBe(trainingActivity($this->user, 1001)->id)
        ->and($rpes[0]->rpe)->toBe(3)
        ->and($rpes[0]->note)->toBe('Synthetic debrief.')
        ->and(array_keys($rpes[0]->getAttributes()))->not->toContain('feeling', 'vs_plan');

    $entries = JournalEntry::forUser($this->user)->orderBy('import_key')->get();
    expect($entries->pluck('import_key')->all())->toBe(['2026-03-02#0', '2026-03-02#1', '2026-03-05#0'])
        ->and($entries[0]->type->value)->toBe('injury')
        ->and($entries[0]->severity)->toBe(2)
        ->and($entries[0]->affects_running)->toBeTrue()
        ->and($entries[1]->affects_running)->toBeNull()
        ->and($entries[2]->value)->toBe(72.4);

    $run = SyncRun::forUser($this->user)->sole();
    expect($run->status)->toBe(SyncStatus::Ok)
        ->and($run->source->value)->toBe('import')
        ->and($run->finished_at)->not->toBeNull()
        ->and(collect($run->counts)->pluck('importer')->all())->toBe(['activities', 'streams', 'profile', 'races', 'wellness']);
});

it('is idempotent: a second run over the same snapshot writes nothing', function () {
    trainingImport($this->user);
    $stamp = trainingActivity($this->user, 1001)->updated_at;
    $this->travel(5)->minutes();

    $counts = trainingImport($this->user);

    foreach ($counts as $table => $kinds) {
        expect($kinds['created'] + $kinds['updated'] + $kinds['deleted'])->toBe(0, "{$table} changed on a re-run");
    }
    expect($counts['activities']['unchanged'])->toBe(4)
        ->and($counts['activity_streams']['unchanged'])->toBe(2)
        ->and($counts['wellness_checkins']['unchanged'])->toBe(2)
        ->and($counts['journal_entries']['unchanged'])->toBe(3)
        ->and(trainingActivity($this->user, 1001)->updated_at->equalTo($stamp))->toBeTrue();

    // Every file read again still has nothing to change.
    trainingForgetChecksums($this->user);
    $again = trainingImport($this->user);
    expect($again['activities'])->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => 4])
        ->and($again['laps'])->toMatchArray(['created' => 0, 'updated' => 0, 'deleted' => 0]);
});

it('reads sex by its first letter and a top zone without a max as open, as the profile file means it', function () {
    trainingFixtureEdit($this->snapshot.'/config/profile.json', function (array $p) {
        $p['sex'] = ' female';
        $p['hr']['zones'][4]['max'] = 0;

        return $p;
    });
    trainingImport($this->user);

    $hr = HrZone::forUser($this->user)->orderBy('zone_index')->get();
    expect(AthleteProfile::forUser($this->user)->value('sex'))->toBe('F')
        ->and($hr)->toHaveCount(5)
        ->and($hr[4]->min_bpm)->toBe(180)
        ->and($hr[4]->max_bpm)->toBeNull();

    trainingFixtureEdit($this->snapshot.'/config/profile.json', function (array $p) {
        $p['sex'] = 'Male';
        $p['hr']['zones'][4]['max'] = '';

        return $p;
    });
    trainingImport($this->user);

    $hr = HrZone::forUser($this->user)->orderBy('zone_index')->get();
    expect(AthleteProfile::forUser($this->user)->value('sex'))->toBe('M')
        ->and($hr)->toHaveCount(5)
        ->and($hr[4]->max_bpm)->toBeNull();

    // a max of 0 below the top is still out of order (no heart rate would ever match it)
    trainingFixtureEdit($this->snapshot.'/config/profile.json', function (array $p) {
        $p['hr']['zones'][2]['max'] = 0;

        return $p;
    });
    $counts = trainingImport($this->user);
    expect($counts['hr_zones']['skipped'])->toBe(1);
});

it('stores every digit of a float, so reading the same files again changes nothing', function () {
    // 17 significant digits, as Strava writes them (PHP's default precision=14 would store
    // 133.18795180723, and every re-read would then look changed)
    trainingFixtureEdit($this->snapshot.'/raw/activities/1001.json', function (array $r) {
        $r['detail']['splits_metric'][0]['average_heartrate'] = 133.18795180722893;
        $r['detail']['splits_metric'][0]['average_speed'] = 2.9861111111111112;
        $r['detail']['laps'][0]['average_speed'] = 3.0133928571428572;
        $r['summary']['average_speed'] = $r['detail']['average_speed'] = 2.9762345678901234;

        return $r;
    });
    trainingImport($this->user);

    $activity = trainingActivity($this->user, 1001);
    $split = Split::forUser($this->user)->where('activity_id', $activity->id)->orderBy('split_index')->firstOrFail();
    expect($split->avg_hr)->toBe(133.18795180722893)
        ->and($split->avg_speed_mps)->toBe(2.9861111111111112)
        ->and($activity->fresh()->avg_speed_mps)->toBe(2.9762345678901234);

    foreach (Activity::forUser($this->user)->get() as $row) {
        $row->forceFill(['derived_at' => now()])->save(); // as mp:derive would
    }
    $derived = Activity::forUser($this->user)->orderBy('id')->pluck('derived_at', 'id')->map->toIso8601String()->all();
    $rawBefore = [];
    $store = $this->raw."/{$this->user->id}";
    foreach ([...glob("{$store}/*.json"), ...glob("{$store}/activities/*"), ...glob("{$store}/streams/*")] as $file) {
        $rawBefore[$file] = filemtime($file).':'.fileinode($file);
    }
    $this->travel(5)->minutes();

    trainingForgetChecksums($this->user);
    $again = trainingImport($this->user);

    foreach ($again as $table => $kinds) {
        expect($kinds['created'] + $kinds['updated'] + $kinds['deleted'])->toBe(0, "{$table} changed on a re-read");
    }
    expect($again['splits']['unchanged'])->toBeGreaterThan(0)
        ->and($again['raw files'])->toMatchArray(['unchanged' => 1, 'updated' => 0])
        ->and(Activity::forUser($this->user)->orderBy('id')->pluck('derived_at', 'id')->map->toIso8601String()->all())->toBe($derived);
    clearstatcache();
    expect(count($rawBefore))->toBe(7); // athlete.json, 4 activities, 2 streams
    foreach ($rawBefore as $file => $stamp) {
        expect(filemtime($file).':'.fileinode($file))->toBe($stamp, basename($file).' was rewritten');
    }
});

it('imports only what changed in the snapshot', function () {
    trainingImport($this->user);
    trainingActivity($this->user, 1001)->forceFill(['derived_at' => now()])->save(); // as mp:derive would
    trainingActivity($this->user, 1003)->forceFill(['derived_at' => now()])->save();

    // Strava renamed one activity and a lap, and a new one arrived.
    trainingFixtureEdit($this->snapshot.'/raw/activities/1001.json', function (array $r) {
        $r['summary']['name'] = $r['detail']['name'] = 'Synthetic renamed run';
        $r['detail']['laps'][1]['name'] = 'Synthetic lap';
        array_pop($r['detail']['best_efforts']);

        return $r;
    });
    trainingFixtureEdit($this->snapshot.'/raw/activities/1004.json', fn (array $r) => $r); // re-encoded: new bytes, same data
    copy($this->snapshot.'/raw/activities/1004.json', $this->snapshot.'/raw/activities/1005.json');
    trainingFixtureEdit($this->snapshot.'/raw/activities/1005.json', function (array $r) {
        $r['summary']['id'] = 1005;
        $r['summary']['id_str'] = '1005';
        $r['summary']['start_date'] = '2026-03-09T08:00:00Z';
        $r['summary']['start_date_local'] = '2026-03-09T09:00:00Z';

        return $r;
    });
    // The journal: the first entry of 03-02 deleted (the second moves up to #0), a new check-in.
    trainingFixtureEdit($this->snapshot.'/config/journal.json', function (array $j) {
        array_shift($j['entries']);
        $j['wellness'][] = ['date' => '2026-03-09', 'sleep_quality' => 5, 'fatigue' => 4, 'soreness' => 5, 'stress' => 4, 'mood' => 5];

        return $j;
    });

    $counts = trainingImport($this->user);

    expect($counts['activities'])->toMatchArray(['created' => 1, 'updated' => 1, 'unchanged' => 3])
        ->and($counts['laps'])->toMatchArray(['created' => 0, 'updated' => 1, 'unchanged' => 1])
        ->and($counts['best_efforts'])->toMatchArray(['deleted' => 1, 'unchanged' => 1])
        ->and($counts['journal_entries'])->toMatchArray(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'deleted' => 1])
        ->and($counts['wellness_checkins'])->toMatchArray(['created' => 1, 'unchanged' => 2]);

    $renamed = trainingActivity($this->user, 1001);
    expect($renamed->name)->toBe('Synthetic renamed run')
        ->and($renamed->derived_at)->toBeNull() // changed: mp:derive must recompute it
        ->and(trainingActivity($this->user, 1003)->derived_at)->not->toBeNull()
        ->and(file_get_contents($this->raw."/{$this->user->id}/activities/1001.json"))
        ->toBe(file_get_contents($this->snapshot.'/raw/activities/1001.json'))
        ->and(trainingActivity($this->user, 1004)->raw_sha256)->toBe(hash_file('sha256', $this->snapshot.'/raw/activities/1004.json'))
        ->and(trainingActivity($this->user, 1005)->local_date->format('Y-m-d'))->toBe('2026-03-09');

    expect(JournalEntry::forUser($this->user)->orderBy('import_key')->pluck('type')->map->value->all())->toBe(['note', 'weight']);
});

it('leaves journal entries made in the app alone', function () {
    $own = JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-03-02']);

    trainingImport($this->user);
    trainingFixtureEdit($this->snapshot.'/config/journal.json', fn (array $j) => ['entries' => []] + $j);
    $counts = trainingImport($this->user);

    expect($counts['journal_entries']['deleted'])->toBe(3)
        ->and(JournalEntry::forUser($this->user)->pluck('id')->all())->toBe([$own->id]);
});

it('keeps an imported entry that left the file when rows were written under it in the app, and says so', function () {
    trainingImport($this->user);
    $entries = JournalEntry::forUser($this->user)->orderBy('import_key')->get();
    expect($entries)->toHaveCount(3);
    $continued = $entries[0];
    JournalFollowup::factory()->for($continued)->create(['local_date' => $continued->local_date, 'rating' => 2]);

    trainingFixtureEdit($this->snapshot.'/config/journal.json', fn (array $j) => ['entries' => []] + $j);
    $import = app(ImportRunner::class);
    $result = $import->run($this->user, new ImportContext($this->snapshot, config('import.raw_root')), $import->resolve(['wellness']));
    $report = $result['reports'][0]->toArray();

    expect($report['error'])->toBeNull()
        ->and($report['counts']['journal_entries']['deleted'])->toBe(2)
        ->and($report['warnings']['journal_entries: no longer in journal.json, kept because rows were written under it in the app'] ?? null)->toBe(1)
        ->and(JournalEntry::forUser($this->user)->pluck('id')->all())->toBe([$continued->id])
        ->and(JournalFollowup::forUser($this->user)->count())->toBe(1);
});

it('runs only the importers named, and dates the zones once activities arrive', function () {
    trainingImport($this->user, only: ['profile']);

    expect(Activity::forUser($this->user)->count())->toBe(0)
        ->and(AthleteProfile::forUser($this->user)->count())->toBe(1)
        ->and(HrZone::forUser($this->user)->value('valid_from')->format('Y-m-d'))
        ->toBe(now($this->user->timezone)->format('Y-m-d'));

    trainingImport($this->user, only: ['activities', 'profile']);

    expect(HrZone::forUser($this->user)->count())->toBe(5)
        ->and(HrZone::forUser($this->user)->pluck('valid_from')->map->format('Y-m-d')->unique()->all())->toBe(['2026-03-02']);
});

it('refuses an unknown importer name', function () {
    expect(fn () => app(ImportRunner::class)->resolve(['nope']))
        ->toThrow(InvalidArgumentException::class, 'Unknown importer or group: nope');
});

it('keeps users apart', function () {
    $other = User::factory()->create();
    $theirs = Activity::factory()->for($other)->create(['strava_id' => 1001, 'name' => 'Theirs']);

    trainingImport($this->user);

    expect($theirs->fresh()->name)->toBe('Theirs')
        ->and(Activity::forUser($other)->count())->toBe(1)
        ->and(Activity::forUser($this->user)->count())->toBe(4)
        ->and(UserScope::actingAs($other, fn () => Activity::query()->pluck('id')->all()))->toBe([$theirs->id])
        ->and(UserScope::actingAs($other, fn () => JournalEntry::query()->count()))->toBe(0)
        ->and(is_dir($this->raw."/{$other->id}"))->toBeFalse();
});

it('marks every activity for a new derive when the imported zones or HR and pace anchors change', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
    // the synthetic run's stream at 1 Hz (heart rate 125 to 151 bpm), so hrTSS, TRIMP and HR zone time exist
    $gz = $this->snapshot.'/raw/streams/1001.json.gz';
    $record = json_decode((string) gzdecode((string) file_get_contents($gz)), true);
    $n = 1080;
    unset($record['streams']['latlng']);
    foreach ([
        'time' => range(0, $n - 1),
        'distance' => array_map(fn (int $i) => $i * 2.8, range(0, $n - 1)),
        'heartrate' => array_map(fn (int $i) => 125 + intdiv($i, 40), range(0, $n - 1)),
        'altitude' => array_fill(0, $n, 100.0),
    ] as $key => $data) {
        $record['streams'][$key]['data'] = $data;
        $record['streams'][$key]['original_size'] = $n;
    }
    file_put_contents($gz, gzencode((string) json_encode($record)));
    trainingImport($this->user);
    $deriver = app(Deriver::class);
    $deriver->run($this->user, $deriver->select($this->user, Deriver::ALL));
    $all = Activity::forUser($this->user)->orderByDesc('start_utc')->pluck('id')->all();
    $metrics = fn () => ActivityMetric::forUser($this->user)->orderBy('activity_id')
        ->get(['activity_id', 'hrtss', 'trimp', 'rtss', 'intensity_factor', 'load'])->toArray();
    $zoneTimes = fn () => ActivityZoneTime::forUser($this->user)->orderBy('activity_id')->orderBy('model')
        ->orderBy('zone_index')->get(['activity_id', 'model', 'zone_index', 'seconds'])->toArray();
    $curve = fn () => DailyLoad::forUser($this->user)->orderBy('local_date')->get(['local_date', 'load', 'ctl', 'atl'])->toArray();
    expect($all)->toHaveCount(4)
        ->and($deriver->select($this->user, Deriver::MISSING))->toBe([])
        ->and(ActivityMetric::forUser($this->user)->whereNotNull('hrtss')->count())->toBe(1)
        ->and(ActivityZoneTime::forUser($this->user)->where('model', 'hr')->count())->toBeGreaterThan(1);

    // the threshold HR changes in profile.json (no zone does)
    $metricsBefore = $metrics();
    $zonesBefore = $zoneTimes();
    trainingFixtureEdit($this->snapshot.'/config/profile.json', function (array $p) {
        $p['hr']['threshold'] = 160;

        return $p;
    });
    $counts = trainingImport($this->user);
    expect($counts['athlete_profiles']['updated'])->toBe(1)
        ->and($counts['hr_zones']['updated'])->toBe(0)
        ->and($counts['activities.derived_at']['updated'])->toBe(4)
        ->and($deriver->select($this->user, Deriver::MISSING))->toBe($all);

    $deriver->run($this->user, $deriver->select($this->user, Deriver::MISSING));
    expect($deriver->select($this->user, Deriver::MISSING))->toBe([])
        ->and($metrics())->not->toBe($metricsBefore)
        ->and($zoneTimes())->toBe($zonesBefore);

    // one zone bound moves (Z2/Z3 at 140 bpm instead of 150)
    $metricsBefore = $metrics();
    $curveBefore = $curve();
    trainingFixtureEdit($this->snapshot.'/config/profile.json', function (array $p) {
        $p['hr']['zones'][1]['max'] = 140;
        $p['hr']['zones'][2]['min'] = 140;

        return $p;
    });
    $counts = trainingImport($this->user);
    expect($counts['athlete_profiles']['updated'])->toBe(0)
        ->and($counts['hr_zones']['updated'])->toBe(2)
        ->and($counts['activities.derived_at']['updated'])->toBe(4)
        ->and($deriver->select($this->user, Deriver::MISSING))->toBe($all);

    $deriver->run($this->user, $deriver->select($this->user, Deriver::MISSING));
    expect($zoneTimes())->not->toBe($zonesBefore)
        ->and($metrics())->toBe($metricsBefore)
        ->and($curve())->toBe($curveBefore);

    // nothing changed: nothing is marked, and an edit to the prose about the athlete marks nothing either
    file_put_contents($this->snapshot.'/config/athlete.md', "# Synthetic\n\nEdited synthetic prose.\n");
    $again = trainingImport($this->user);
    expect($again)->not->toHaveKey('activities.derived_at')
        ->and($again['athlete_profiles']['updated'])->toBe(1)
        ->and($deriver->select($this->user, Deriver::MISSING))->toBe([]);
});
