<?php

use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Payloads\Volume;
use App\Models\ActivityZoneTime;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Statistics: GET /api/v1/training/stats/{volume,load,zones,efficiency}. Totals and buckets keep
| a missing figure apart from a real zero, comparisons name their baseline, thresholds and tiers
| come from Analytics\Load, zone buckets keep their three states - and another user's rows never
| count.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('totals a window per session, counting what was not measured instead of adding a zero', function () {
    F::run($this->user, '2026-06-01', ['distance_m' => 10000.0, 'moving_time_s' => 3000, 'elevation_gain_m' => 100.0]);
    F::treadmill($this->user, '2026-06-02', ['distance_m' => 8000.0, 'moving_time_s' => 2400]);
    F::run($this->user, '2026-05-20', ['distance_m' => 6000.0, 'moving_time_s' => 1800]); // the comparison window
    $other = F::user();
    F::run($other, '2026-06-03', ['distance_m' => 42000.0]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/volume?start=2026-06-01&end=2026-06-14&compare=prior')
        ->assertOk()->json();
    $t = $res['totals'];

    expect($t['activities'])->toBe(2)
        ->and($t['distance_m'])->toEqual(18000.0)
        ->and($t['elevation_gain_m'])->toEqual(100.0)
        ->and($t['missing']['elevation_gain_m'])->toBe(1)
        ->and($t['caveats'])->not->toBeEmpty()
        ->and($t['pace_s_per_km'])->toEqual(300.0)
        ->and($t['rest_days'])->toBe(12)
        ->and($res['compare']['baseline'])->toMatchArray(['mode' => 'prior', 'start' => '2026-05-18', 'end' => '2026-05-31'])
        ->and($res['compare']['baseline']['label'])->not->toBe('')
        ->and($res['compare']['previous']['distance_m'])->toEqual(6000.0)
        ->and($res['compare']['delta']['distance_m'])->toEqual(['abs' => 12000.0, 'pct' => 200.0, 'better' => null]) // volume is described, never judged
        ->and($res['compare']['delta']['activities']['better'])->toBeNull()
        ->and($res['compare']['delta']['moving_time_s']['better'])->toBeNull()
        ->and($res['compare']['delta']['avg_hr']['better'])->toBeNull() // no honest direction
        ->and($res['filters']['sports'])->toBe(['Run', 'TrailRun', 'VirtualRun']);
});

it('gives a direction only to pace and GAP: volume is described, never judged', function () {
    $now = ['activities' => 3, 'distance_m' => 20000.0, 'moving_time_s' => 6000.0, 'load' => 120.0, 'pace_s_per_km' => 290.0, 'gap_s_per_km' => 310.0, 'avg_hr' => 150.0];
    $before = ['activities' => 5, 'distance_m' => 40000.0, 'moving_time_s' => 12000.0, 'load' => 240.0, 'pace_s_per_km' => 300.0, 'gap_s_per_km' => 300.0, 'avg_hr' => 145.0];
    $d = Volume::delta($now, $before);

    expect($d['pace_s_per_km'])->toEqual(['abs' => -10.0, 'pct' => -3.3, 'better' => true])
        ->and($d['gap_s_per_km']['better'])->toBeFalse()
        // a taper: half the kilometres, time and load - a change in words, not a worse week
        ->and($d['distance_m'])->toEqual(['abs' => -20000.0, 'pct' => -50.0, 'better' => null])
        ->and($d['activities']['better'])->toBeNull()
        ->and($d['moving_time_s']['better'])->toBeNull()
        ->and($d['load']['better'])->toBeNull()
        ->and($d['avg_hr']['better'])->toBeNull();
});

it('buckets the window, filling a week with no running with zeros and a week before the data with nulls', function () {
    F::run($this->user, '2026-06-03');

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/volume?start=2026-05-18&end=2026-06-17&bucket=week&compare=none')
        ->assertOk()->json('volume');
    $b = collect($res['buckets'])->keyBy('bucket');

    expect($b->keys()->all())->toBe(['2026-06-01', '2026-06-08', '2026-06-15'])  // the window is clamped to the first activity
        ->and($b['2026-06-01']['values']['distance_m'])->toEqual(10000.0)
        ->and($b['2026-06-08']['sessions'])->toBe(0)
        ->and($b['2026-06-08']['values']['distance_m'])->toEqual(0.0)
        ->and($b['2026-06-15']['partial'])->toBeTrue()
        ->and($res['previous_total'])->toBeNull();

    // a window entirely before the first activity: unavailable, not a rest period
    $before = $this->getJson('/api/v1/training/stats/volume?start=2026-01-01&end=2026-01-31')->assertOk()->json();
    expect($before['totals']['distance_m'])->toBeNull()
        ->and($before['totals']['window_unavailable'])->toContain('predates')
        ->and($before['compare']['previous_unavailable'])->not->toBeNull()
        ->and(collect($before['volume']['buckets'])->pluck('values.distance_m')->unique()->all())->toBe([null]);
});

it('compares every bucket with the days the whole window is compared with, a clipped first week included', function () {
    // 12w up to Wednesday 2026-06-17 starts on Thursday 2026-03-26: its first week is clipped,
    // so the window touches 13 week buckets while the prior window is its own 84 days before
    F::run($this->user, '2025-12-28', ['distance_m' => 7000.0]);  // 91 days back: outside the prior window
    F::run($this->user, '2026-01-10', ['distance_m' => 10000.0]);
    F::run($this->user, '2026-03-20', ['distance_m' => 5000.0]);  // the prior window's last week
    F::run($this->user, '2026-04-01', ['distance_m' => 8000.0]);
    F::run($this->user, '2026-06-16', ['distance_m' => 12000.0]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/volume?range=12w&bucket=week&compare=prior')
        ->assertOk()->json();
    $buckets = collect($res['volume']['buckets']);

    expect($res['compare']['baseline'])->toMatchArray(['start' => '2026-01-01', 'end' => '2026-03-25', 'days' => 84])
        ->and($buckets)->toHaveCount(13)
        ->and($buckets->first()['clipped'])->toBeTrue()
        ->and($buckets->first()['previous']['start'])->toBe('2026-01-01')
        ->and($buckets->last()['previous']['end'])->toBe('2026-03-25')
        ->and($res['compare']['previous']['distance_m'])->toEqual(15000.0)
        ->and($res['volume']['previous_total']['distance_m'])->toEqual($res['compare']['previous']['distance_m'])
        ->and($buckets->sum('previous.sessions'))->toBe($res['compare']['previous']['activities']);
    foreach (['moving_time_s', 'elevation_gain_m', 'load'] as $key) {
        expect($res['volume']['previous_total'][$key])->toEqual($res['compare']['previous'][$key]);
    }
});

it('compares this week with the same days of last week and splits it by sport', function () {
    F::run($this->user, '2026-06-08'); // last Monday
    F::run($this->user, '2026-06-12'); // last Friday: in last week's total, not in the same-days comparison
    F::run($this->user, '2026-06-16');
    F::gym($this->user, '2026-06-17');

    $week = $this->actingAs($this->user)->getJson('/api/v1/training/stats/volume?sport=all')->assertOk()->json('week');
    $cards = collect($week['cards'])->keyBy('key');

    expect($week['start'])->toBe('2026-06-15')
        ->and($week['days_elapsed'])->toBe(3)
        ->and($cards['distance_m']['value'])->toEqual(10000.0)
        ->and($cards['distance_m']['previous'])->toEqual(10000.0)
        ->and($cards['distance_m']['last_week_total'])->toEqual(20000.0)
        ->and($cards['load']['value'])->toEqual(105.0)
        ->and($cards['elevation_gain_m']['coverage']['missing'])->toBe(1) // the gym session: nothing to count, said
        ->and(collect($week['by_sport'])->pluck('sport_type')->sort()->values()->all())->toBe(['Run', 'WeightTraining']);
});

it('ships the load lanes with every tier and threshold from the analytics, as positions', function () {
    F::dailyLoads($this->user, '2026-01-01', '2026-06-17');
    $other = F::user();
    F::dailyLoads($other, '2026-06-01', '2026-06-17', 200.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/load?range=90d')->assertOk()->json();

    expect($res['daily'])->toHaveCount(90)
        ->and(collect($res['daily'])->pluck('load')->unique()->all())->toEqual([50.0])  // not the other user's 200
        ->and($res['metrics']['acwr']['tier'])->toBe('C')
        ->and($res['metrics']['ctl']['tier'])->toBe('B')
        ->and($res['thresholds'])->toEqual(Load::thresholds())
        ->and($res['current']['as_of'])->toBe('2026-06-17')
        ->and($res['current']['acwr_position'])->toBe(Load::acwrVerdict(1.0))
        ->and($res['current']['tsb_band'])->not->toBeNull()
        ->and($res['warmup']['ctl_settled'])->toBeTrue()
        ->and($res['fitness']['change_7d'])->not->toBeNull()
        ->and($res['window']['start'])->toBe('2026-03-20')
        ->and($res['freshness']['metrics_through'])->toBe('2026-06-17')
        ->and($res['freshness']['reasons'])->toContain(['code' => 'never_synced']);
});

it('says when there is no load yet, and flags a run that more than doubles the longest of the 30 days before', function () {
    F::run($this->user, '2026-06-01', ['distance_m' => 8000.0]);
    F::run($this->user, '2026-06-15', ['distance_m' => 20000.0, 'moving_time_s' => 6600]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/load')->assertOk()->json();

    expect($res['daily'])->toBe([])
        ->and($res['window_unavailable'])->not->toBeNull()
        ->and($res['current'])->toBeNull();
    $spike = collect($res['spikes']['sessions'])->firstWhere('local_date', '2026-06-15');
    expect($spike['distance']['ratio'])->toEqual(2.5)
        ->and($spike['distance']['band'])->toBe('over_100')
        ->and($res['spikes']['flagged'])->toBe(1)
        ->and($res['spikes']['bands'][0]['hr'])->toEqual(2.28)
        ->and($res['spikes']['measures']['distance']['studied'])->toBeTrue()
        ->and($res['spikes']['measures']['time']['studied'])->toBeFalse();
});

it('compares the morning recovery with the user\'s own baseline, never another user\'s', function () {
    foreach (range(1, 10) as $d) {
        WellnessCheckin::factory()->for($this->user)->create(['local_date' => CarbonImmutable::parse(F::TODAY)->subDays($d)->format('Y-m-d'), 'resting_hr' => 50]);
    }
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => F::TODAY, 'resting_hr' => 54]);
    $other = F::user();
    WellnessCheckin::factory()->for($other)->create(['local_date' => F::TODAY, 'resting_hr' => 90]);

    $rec = $this->actingAs($this->user)->getJson('/api/v1/training/stats/load')->assertOk()->json('recovery');
    $rhr = collect($rec['fields'])->firstWhere('key', 'resting_hr');

    expect($rec['checked_in'])->toBeTrue()
        ->and($rhr['today'])->toBe(54)
        ->and($rhr['baseline']['mean'])->toEqual(50.0)
        ->and($rhr['baseline']['n'])->toBe(10)
        ->and($rhr['delta'])->toEqual(4.0);
});

it('keeps zone buckets in three states: zone time, no sessions, sessions without zone data', function () {
    F::hrZones($this->user, '2026-01-01');
    $a = F::run($this->user, '2026-06-02');
    foreach ([[0, 600.0], [1, 1800.0], [2, 600.0]] as [$i, $s]) {
        ActivityZoneTime::factory()->for($a)->create(['model' => 'hr', 'zone_index' => $i, 'zone_name' => 'Z'.($i + 1), 'seconds' => $s]);
    }
    F::run($this->user, '2026-06-16', [], ['moving_sample_s' => null]); // no stream: no zone time
    $other = F::user();
    $theirs = F::run($other, '2026-06-03');
    ActivityZoneTime::factory()->for($theirs)->create(['model' => 'hr', 'zone_index' => 4, 'zone_name' => 'Z5', 'seconds' => 9999.0]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/zones?start=2026-06-01&end=2026-06-17&bucket=week')->assertOk()->json();
    $b = collect($res['by_bucket']['buckets'])->keyBy('bucket');

    expect($res['total_s'])->toEqual(3000.0)
        ->and(collect($res['totals'])->firstWhere('zone_index', 1)['share_pct'])->toEqual(60.0)
        ->and(collect($res['totals'])->firstWhere('zone_index', 4)['seconds'])->toEqual(0.0)
        ->and($b['2026-06-01']['state'])->toBe('zones')
        ->and($b['2026-06-08']['state'])->toBe('no_sessions')
        ->and($b['2026-06-08']['zones'][0]['seconds'])->toEqual(0.0)
        ->and($b['2026-06-15']['state'])->toBe('no_zone_data')
        ->and($b['2026-06-15']['zones'][0]['seconds'])->toBeNull()
        ->and($res['coverage']['without_zones'])->toBe(1)
        ->and($res['coverage']['missing'][0]['reason'])->toBe('no_stream')
        ->and($res['bounds'][1]['lo'])->toBe(130)
        ->and($res['available_models'])->toBe(['hr']);
});

it('explains an empty zone table and names an unreadable model', function () {
    F::run($this->user, '2026-06-02');

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/zones?model=lactate')->assertOk()->json();

    expect($res['model'])->toBe('hr')
        ->and($res['filters']['unreadable'])->toContain('model')
        ->and($res['totals_unavailable']['code'])->toBe('no_zones_configured');
});

it('tracks efficiency month by month over ordinary runs and at a fixed heart-rate band from the zones', function () {
    F::hrZones($this->user, '2026-01-01', 130); // zone 2 is 130-150
    F::run($this->user, '2026-05-05', ['avg_hr' => 140.0], ['efficiency_factor' => 0.020, 'gap_avg_speed_mps' => 3.0]);
    F::run($this->user, '2026-05-12', ['avg_hr' => 145.0], ['efficiency_factor' => 0.022, 'gap_avg_speed_mps' => 3.2]);
    F::run($this->user, '2026-05-19', ['avg_hr' => 160.0], ['efficiency_factor' => 0.024, 'gap_avg_speed_mps' => 3.6]); // outside the band
    F::run($this->user, '2026-05-26', ['workout_type' => 1], ['efficiency_factor' => 0.030]); // a race: not ordinary
    F::run($this->user, '2026-05-27', ['moving_time_s' => 1200], ['efficiency_factor' => 0.030]); // under 30 min
    $other = F::user();
    F::run($other, '2026-05-06', ['avg_hr' => 140.0], ['efficiency_factor' => 0.050]);
    F::hrZones($other, '2026-01-01', 100); // another user's zones never become the band's choices

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/stats/efficiency?months=3')->assertOk()->json();
    $may = collect($res['months'])->firstWhere('month', '2026-05');
    $april = collect($res['months'])->firstWhere('month', '2026-04');

    expect($res['band_options'])->toHaveCount(5)
        ->and($res['band_options'][1])->toMatchArray(['zone_index' => 1, 'name' => 'Z2', 'lo' => 130, 'hi' => 150])
        ->and($res['band_options'][4]['hi'])->toBeNull();
    expect($res['band'])->toMatchArray(['lo' => 130.0, 'hi' => 150.0, 'source' => 'zone', 'zone_index' => 1])
        ->and($may['runs'])->toBe(3)
        ->and($may['efficiency_factor']['median'])->toEqual(0.022)
        ->and($may['band']['runs'])->toBe(2)
        ->and($may['band']['gap_s_per_km']['median'])->toEqual(round((1000 / 3.0 + 1000 / 3.2) / 2, 1))
        ->and($may['few'])->toBeTrue()
        ->and($april['runs'])->toBeNull()
        ->and($april['unavailable'])->toBe('before_first_activity');

    $q = $this->getJson('/api/v1/training/stats/efficiency?months=3&band_lo=155&band_hi=170')->assertOk()->json();
    expect($q['band']['source'])->toBe('query')
        ->and(collect($q['months'])->firstWhere('month', '2026-05')['band']['runs'])->toBe(1);
});

it('reads every range preset in the user\'s own calendar and week start', function () {
    F::run($this->user, '2025-01-06');
    $this->actingAs($this->user);
    $window = fn (string $q) => array_values(array_intersect_key(
        $this->getJson('/api/v1/training/stats/volume?'.$q)->assertOk()->json('filters'), array_flip(['start', 'end'])));

    expect($window('range=this-week'))->toBe(['2026-06-15', '2026-06-17'])
        ->and($window('range=last-week'))->toBe(['2026-06-08', '2026-06-14'])
        ->and($window('range=last-month'))->toBe(['2026-05-01', '2026-05-31'])
        ->and($window('range=ytd'))->toBe(['2026-01-01', '2026-06-17'])
        ->and($window('range=12w'))->toBe(['2026-03-26', '2026-06-17'])
        ->and($window('range=30d'))->toBe(['2026-05-19', '2026-06-17'])
        ->and($window('range=all'))->toBe(['2025-01-06', '2026-06-17'])
        ->and($window('end=2026-02-28'))->toBe(['2026-01-30', '2026-02-28'])
        ->and($window('start=2026-02-01'))->toBe(['2026-02-01', '2026-06-17']);

    $this->user->forceFill(['week_start' => 'sunday'])->save();
    expect($window('range=this-week'))->toBe(['2026-06-14', '2026-06-17']);
});
