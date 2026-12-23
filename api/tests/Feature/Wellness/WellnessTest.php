<?php

use App\Models\JournalEntry;
use App\Models\SessionRpe;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The subjective layer: the morning check-in (one record per day, PUT field by field, null clears,
| 5 always good, the 30-day baseline with nulls left out), session RPE (Borg CR10, sRPE, retired
| fields dropped, a merge never erases the note) and the journal (injury / illness / note /
| weight); three stores never merged, another user's rows never reached.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('writes the check-in field by field: present written, null cleared, absent left alone', function () {
    $this->actingAs($this->user);
    $first = $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['sleep' => '7h20', 'fatigue' => 4, 'soreness' => 5, 'weight_kg' => '72,4'])
        ->assertCreated()->json();
    expect($first['record']['sleep_s'])->toBe(26400)
        ->and($first['record']['weight_kg'])->toEqual(72.4)
        ->and($first['record']['soreness'])->toBe(5)
        ->and($first['record']['composite'])->toBeNull() // two of five: no partial sum
        ->and($first['record']['answered'])->toBe(2)
        ->and($first['logged'])->toBeTrue()
        ->and($first['written'])->toMatchArray(['date' => F::TODAY, 'version' => 1, 'created' => true]);

    $second = $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['weight_kg' => null, 'mood' => 3, 'flags' => ['alcohol' => true], 'version' => 1])
        ->assertOk()->json('record');
    expect($second['weight_kg'])->toBeNull()
        ->and($second['fatigue'])->toBe(4)
        ->and($second['sleep_s'])->toBe(26400)
        ->and($second['flags'])->toBe(['alcohol' => true])
        ->and($second['version'])->toBe(2);

    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['mood' => 2, 'version' => 1])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.mood', 3);
    expect(WellnessCheckin::query()->count())->toBe(1);
});

it('refuses what it cannot read instead of dropping it, and a day ahead', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['fatigue' => 6])->assertStatus(422)->assertJsonPath('errors.fatigue.0', 'between');
    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['fatigue' => 0])->assertStatus(422);
    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['sleep' => 'dugo'])->assertStatus(422)->assertJsonPath('errors.sleep.0', 'sleep_format');
    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['flags' => ['party' => true]])->assertStatus(422);
    $this->putJson('/api/v1/wellness/checkin/2026-06-18', ['mood' => 4])->assertStatus(422)->assertJsonPath('errors.date.0', 'future_date');
    expect(WellnessCheckin::query()->count())->toBe(0);
});

it('baselines each field over the 30 days before, nulls excluded, with its n; a missing day is not a zero', function () {
    foreach ([1 => 3, 2 => 5, 3 => null, 40 => 1] as $back => $mood) {
        WellnessCheckin::factory()->for($this->user)->create(['local_date' => CarbonImmutable::parse(F::TODAY)->subDays($back)->format('Y-m-d'),
            'mood' => $mood, 'sleep_quality' => null, 'fatigue' => null, 'soreness' => null, 'stress' => null, 'resting_hr' => null,
            'sleep_s' => null, 'hrv_rmssd_ms' => null, 'weight_kg' => null, 'motivation' => null]);
    }
    $res = $this->actingAs($this->user)->getJson('/api/v1/wellness/checkin')->assertOk()->json();

    expect($res['record'])->toBeNull()
        ->and($res['logged'])->toBeFalse()
        ->and($res['baseline']['mood'])->toMatchArray(['mean' => 4.0, 'n' => 2, 'from' => '2026-05-18', 'to' => '2026-06-16'])
        ->and($res['baseline']['resting_hr']['mean'])->toBeNull()
        ->and($res['baseline']['resting_hr']['n'])->toBe(0)
        ->and($res['registry']['composite']['keys'])->toBe(['sleep_quality', 'fatigue', 'soreness', 'stress', 'mood'])
        ->and(collect($res['registry']['fields'])->firstWhere('key', 'soreness')['polarity'])->toBe('higher_is_better')
        // the screens colour a delta by the direction the API names (5 is always good, so the sum is too)
        ->and($res['registry']['composite']['polarity'])->toBe('higher_is_better')
        ->and(collect($res['registry']['fields'])->pluck('polarity', 'key')->all())->toMatchArray([
            'sleep_s' => 'higher_is_better', 'sleep_quality' => 'higher_is_better', 'fatigue' => 'higher_is_better',
            'stress' => 'higher_is_better', 'mood' => 'higher_is_better', 'resting_hr' => 'lower_is_better',
            'hrv_rmssd_ms' => 'higher_is_better', 'weight_kg' => null,
        ]);

    $list = $this->getJson('/api/v1/wellness/checkins')->assertOk()->json();
    expect($list['days'])->toHaveCount(42)
        ->and($list['days'][0]['date'])->toBe(F::TODAY)
        ->and($list['days'][0]['record'])->toBeNull()
        ->and($list['coverage']['logged'])->toBe(3); // day 3 answered nothing: not logged
});

it('rates a session (Borg 0-10), merges the note, drops retired fields and removes an empty debrief', function () {
    $run = F::run($this->user, '2026-06-16', ['moving_time_s' => 3000]);
    $this->actingAs($this->user);

    $res = $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['rpe' => 6, 'feeling' => 4, 'tags' => ['x']])->assertCreated()->json();
    expect($res['rating'])->toMatchArray(['rpe' => 6, 'source' => 'session', 'srpe_load' => 300.0, 'rated' => true, 'version' => 1]);

    $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['note' => 'Teške noge.'])->assertOk();
    $both = $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['rpe' => 7])->assertOk()->json('rating');
    expect($both['rpe'])->toBe(7)->and($both['note'])->toBe('Teške noge.')->and($both['version'])->toBe(3);

    // a body with nothing writable answers with what is on file
    $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['vs_plan' => 'harder'])->assertOk()->assertJsonPath('written', null);
    $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['rpe' => 11])->assertStatus(422)->assertJsonPath('errors.rpe.0', 'between');

    $this->putJson("/api/v1/wellness/rpe/{$run->id}", ['rpe' => null, 'note' => null])->assertOk()->assertJsonPath('deleted', true);
    expect(SessionRpe::query()->count())->toBe(0);
});

it('reads Strava\'s perceived exertion as rated, and lists the window\'s sessions with their ratings', function () {
    F::run($this->user, '2026-06-15', ['perceived_exertion' => 5.0, 'moving_time_s' => 2400]);
    F::run($this->user, '2026-06-16', ['moving_time_s' => 200]); // under five minutes: not asked
    $unrated = F::run($this->user, '2026-06-16', ['moving_time_s' => 1800]);
    $res = $this->actingAs($this->user)->getJson('/api/v1/wellness/rpe')->assertOk()->json();

    expect($res['counts'])->toBe(['sessions' => 2, 'rated' => 1, 'unrated' => 1])
        ->and($res['sessions'][0]['activity']['id'])->toBe($unrated->id)
        ->and($res['sessions'][1]['rating']['source'])->toBe('device')
        ->and($res['sessions'][1]['rating']['srpe_load'])->toEqual(200.0);
});

it('keeps the journal: create once per client_id, edit field by field, filter by type, open injuries kept', function () {
    $this->actingAs($this->user);
    $old = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2025-10-01', 'resolved' => false, 'label' => 'Stara Ahilova']);
    $body = ['client_id' => 'j-11111111', 'type' => 'injury', 'date' => '2026-06-16', 'area' => 'calf', 'label' => 'List, levi', 'severity' => 2];
    $made = $this->postJson('/api/v1/wellness/journal', $body)->assertCreated()->json('entry');
    $this->postJson('/api/v1/wellness/journal', $body)->assertOk()->assertJsonPath('entry.id', $made['id']);
    $this->postJson('/api/v1/wellness/journal', ['type' => 'weight', 'date' => F::TODAY])->assertStatus(422)->assertJsonPath('errors.value.0', 'required');
    $this->postJson('/api/v1/wellness/journal', ['type' => 'weight', 'date' => F::TODAY, 'value' => '72,6'])->assertCreated()->assertJsonPath('entry.value', 72.6);
    $this->postJson('/api/v1/wellness/journal', ['type' => 'note', 'date' => '2026-06-18', 'note' => 'x'])->assertStatus(422)->assertJsonPath('errors.date.0', 'future_date');
    $this->postJson('/api/v1/wellness/journal', ['type' => 'injury', 'severity' => 6])->assertStatus(422)->assertJsonPath('errors.severity.0', 'between');

    $edit = $this->patchJson("/api/v1/wellness/journal/{$made['id']}", ['resolved_on' => F::TODAY, 'version' => 1])->assertOk()->json('entry');
    expect($edit['resolved'])->toBeTrue()->and($edit['label'])->toBe('List, levi')->and($edit['version'])->toBe(2);
    $this->patchJson("/api/v1/wellness/journal/{$made['id']}", ['severity' => 3, 'version' => 1])->assertStatus(409);

    $injuries = $this->getJson('/api/v1/wellness/journal?type=injury')->assertOk()->json();
    expect($injuries['count'])->toBe(1)
        ->and($injuries['filters']['active'][0])->toBe(['key' => 'type', 'value' => 'injury'])
        ->and(collect($injuries['open_before'])->pluck('id')->all())->toBe([$old->id])
        ->and($this->getJson('/api/v1/wellness/journal?type=bogus')->json('filters.unreadable'))->toBe(['type'])
        ->and($this->getJson('/api/v1/wellness/journal?q=list')->json('count'))->toBe(1);

    $this->deleteJson("/api/v1/wellness/journal/{$made['id']}")->assertOk();
    expect(JournalEntry::query()->whereKey($made['id'])->exists())->toBeFalse();
});

it('keeps the three stores apart and another user\'s rows out of reach (404, nothing changed)', function () {
    $other = F::user();
    $theirRun = F::run($other, '2026-06-16');
    $theirEntry = JournalEntry::factory()->for($other)->create(['note' => 'Theirs.']);
    WellnessCheckin::factory()->for($other)->create(['local_date' => F::TODAY, 'mood' => 1]);
    SessionRpe::factory()->for($other)->create(['activity_id' => $theirRun->id, 'rpe' => 9, 'local_date' => '2026-06-16']);
    $this->actingAs($this->user);

    $this->getJson("/api/v1/wellness/rpe/{$theirRun->id}")->assertNotFound();
    $this->putJson("/api/v1/wellness/rpe/{$theirRun->id}", ['rpe' => 1])->assertNotFound();
    $this->deleteJson("/api/v1/wellness/rpe/{$theirRun->id}")->assertNotFound();
    $this->patchJson("/api/v1/wellness/journal/{$theirEntry->id}", ['note' => 'Mine.'])->assertNotFound();
    $this->deleteJson("/api/v1/wellness/journal/{$theirEntry->id}")->assertNotFound();
    expect($this->getJson('/api/v1/wellness/checkin')->json('record'))->toBeNull()
        ->and($this->getJson('/api/v1/wellness/journal?from=2020-01-01')->json('count'))->toBe(0);

    // my own check-in for the same day is a separate row; theirs is untouched
    $this->putJson('/api/v1/wellness/checkin/'.F::TODAY, ['mood' => 5])->assertCreated();
    expect(DB::table('wellness_checkins')->where('user_id', $other->id)->value('mood'))->toBe(1)
        ->and(DB::table('session_rpes')->where('activity_id', $theirRun->id)->value('rpe'))->toBe(9)
        ->and(DB::table('journal_entries')->where('id', $theirEntry->id)->value('note'))->toBe('Theirs.');
});
