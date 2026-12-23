<?php

use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The Body page (what is open, then the diary by day), an entry's own page and the list of the
| closed ones. A day without a rated row is null and a recorded 0 is 0; several rows on a day
| give that day's worst rating; the app asks whether it is over, and never decides it. A record
| that came back counts its days from that day, and the time it stood closed is not silence.
| Today is Wednesday 2026-06-17.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->actingAs($this->user);
});

/** Written at noon of $date: the day an entry or a row is about is, unless a test says otherwise, the day it was written. */
function bodyWritten(string $date): array
{
    return ['created_at' => "{$date} 12:00:00", 'updated_at' => "{$date} 12:00:00"];
}

/** An injury of the test's user that began on $date and was written down that day. */
function bodyInjury(string $date, array $attributes = []): JournalEntry
{
    return JournalEntry::factory()->for(test()->user)->injury()->create($attributes + ['local_date' => $date] + bodyWritten($date));
}

/** Rows under $entry, each written on its own day: [date, rating|null, attributes]... in the order given. */
function bodyRows(JournalEntry $entry, array ...$rows): void
{
    foreach ($rows as $row) {
        JournalFollowup::factory()->for($entry)->create(($row[2] ?? []) + ['local_date' => $row[0], 'rating' => $row[1], 'note' => null] + bodyWritten($row[0]));
    }
}

it('draws an open record: the worst rating per day, a gap as null, a recorded 0 as 0, the newest rating', function () {
    $knee = bodyInjury('2026-06-11', ['area' => 'knee', 'side' => 'right', 'label' => 'Knee, outside']);
    bodyRows($knee,
        ['2026-06-11', 6],
        ['2026-06-12', 3], ['2026-06-12', 5], ['2026-06-12', null, ['note' => 'No number, only words.']],
        ['2026-06-14', null, ['training' => 'none']],
        ['2026-06-15', 0],
        ['2026-06-16', 2], ['2026-06-16', 1],
    );

    $body = $this->getJson('/api/v1/wellness/body')->assertOk()->json();
    $card = $body['open'][0];

    expect($body['open'])->toHaveCount(1)
        ->and($card['series'])->toBe([
            ['date' => '2026-06-11', 'rating' => 6],
            ['date' => '2026-06-12', 'rating' => 5],   // three rows: the worst of the rated two
            ['date' => '2026-06-13', 'rating' => null], // nothing written
            ['date' => '2026-06-14', 'rating' => null], // written, not rated: unknown, not zero
            ['date' => '2026-06-15', 'rating' => 0],    // a zero that was recorded
            ['date' => '2026-06-16', 'rating' => 2],
            ['date' => '2026-06-17', 'rating' => null], // today, still to be written
        ])
        ->and($card['entry'])->toMatchArray(['id' => $knee->id, 'side' => 'right', 'followups' => 8, 'day' => 7,
            'last' => ['date' => '2026-06-16', 'rating' => 1]]) // the newest row, not the day's worst
        ->and($card['quiet_days'])->toBe(1)
        ->and($card['ask'])->toBeNull()
        ->and($body['scale'])->toBe(['min' => 0, 'max' => 10])
        ->and($body['ask'])->toBe(['silent_days' => 7, 'painfree_days' => 2, 'snooze_days' => 7])
        ->and($body['trainings'])->toBe(['as_planned', 'felt_it', 'shortened', 'could_not', 'none'])
        ->and($body['symptoms'])->toBe(['fever', 'throat', 'nose', 'cough', 'stomach', 'fatigue'])
        ->and($body['sides'])->toBe(['left', 'right', 'both']);
});

it('keeps an open record\'s bars to the last 14 days and lists every open one, the most recently written first', function () {
    $old = bodyInjury('2026-01-05', ['label' => 'Old and quiet']);
    $ill = JournalEntry::factory()->for($this->user)->illness()->create(['local_date' => '2026-06-16']);
    $mid = bodyInjury('2026-05-01', ['label' => 'Written yesterday']);
    bodyRows($mid, ['2026-05-01', 4], ['2026-06-16', 2]);
    $new = bodyInjury('2026-06-16', ['label' => 'Began yesterday']);
    bodyInjury('2026-06-01', ['resolved' => true, 'resolved_on' => '2026-06-05']);
    JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-16']); // a note is never a card

    $open = $this->getJson('/api/v1/wellness/body')->assertOk()->json('open');

    // 16 June three times (the newest id first), then the one nobody wrote about since January
    expect(array_column(array_column($open, 'entry'), 'id'))->toBe([$new->id, $mid->id, $ill->id, $old->id])
        ->and($open[1]['series'])->toHaveCount(14)
        ->and($open[1]['series'][0]['date'])->toBe('2026-06-04')
        ->and($open[1]['series'][13])->toBe(['date' => '2026-06-17', 'rating' => null])
        ->and($open[1]['series'][12])->toBe(['date' => '2026-06-16', 'rating' => 2])
        ->and($open[1]['entry']['last'])->toBe(['date' => '2026-06-16', 'rating' => 2])
        ->and(array_column($open[0]['series'], 'date'))->toBe(['2026-06-16', '2026-06-17']) // never before it began
        ->and($open[3]['quiet_days'])->toBe(163)
        ->and($open[3]['entry']['day'])->toBe(164)
        ->and($open[3]['entry']['last'])->toBeNull();
});

it('asks whether it is over after two rated days at 0 or a week of silence, and not before ask_after', function () {
    $ask = fn (JournalEntry $e) => collect($this->getJson('/api/v1/wellness/body')->json('open'))->firstWhere('entry.id', $e->id)['ask'];

    // two newest rated days both 0: an unrated day between them does not count against it
    $painfree = bodyInjury('2026-06-01');
    bodyRows($painfree, ['2026-06-10', 4], ['2026-06-13', 0], ['2026-06-14', null, ['note' => 'Fine.']], ['2026-06-16', 0]);
    // a 0 and then a 1 on the same day: that day's worst is 1
    $almost = bodyInjury('2026-06-01');
    bodyRows($almost, ['2026-06-15', 0], ['2026-06-16', 0], ['2026-06-16', 1]);
    // one rated day is not two
    $once = bodyInjury('2026-06-12');
    bodyRows($once, ['2026-06-16', 0]);
    // nothing for seven days / for six
    $silent = bodyInjury('2026-06-01');
    bodyRows($silent, ['2026-06-10', 3]);
    $recent = bodyInjury('2026-06-01');
    bodyRows($recent, ['2026-06-11', 3]);
    // never written about: silence counts from its own date
    $bare = bodyInjury('2026-06-10');

    expect($ask($painfree))->toBe('painfree')
        ->and($ask($almost))->toBeNull()
        ->and($ask($once))->toBeNull()
        ->and($ask($silent))->toBe('silent')
        ->and($ask($recent))->toBeNull()
        ->and($ask($bare))->toBe('silent');

    // "ask me in a week": quiet until that day, asked again on it
    $this->patchJson("/api/v1/wellness/journal/{$painfree->id}", ['ask_after' => '2026-06-18'])->assertOk();
    $this->patchJson("/api/v1/wellness/journal/{$silent->id}", ['ask_after' => F::TODAY])->assertOk();
    expect($ask($painfree))->toBeNull()->and($ask($silent))->toBe('silent');
    $this->travelTo(CarbonImmutable::parse('2026-06-18 08:00:00', 'UTC'));
    expect($ask($painfree))->toBe('painfree');

    // the page of the entry says the same, and a closed record is never asked about
    expect($this->getJson("/api/v1/wellness/journal/{$painfree->id}")->json('ask'))->toBe('painfree');
    $this->postJson("/api/v1/wellness/journal/{$painfree->id}/followups", ['kind' => 'closed', 'date' => '2026-06-17'])->assertCreated();
    expect($this->getJson("/api/v1/wellness/journal/{$painfree->id}")->json('ask'))->toBeNull();

    // it came back: the zeros from before the closing no longer say it is over
    $this->postJson("/api/v1/wellness/journal/{$painfree->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-18', 'note' => 'Back.'])->assertCreated();
    expect($ask($painfree))->toBeNull();
    $this->postJson("/api/v1/wellness/journal/{$painfree->id}/followups", ['date' => '2026-06-18', 'rating' => 0])->assertCreated();
    expect($ask($painfree))->toBeNull(); // one rated day since
});

it('does not count silence from a day the athlete has only just written about', function () {
    $card = fn (JournalEntry $e) => array_intersect_key(collect($this->getJson('/api/v1/wellness/body')->json('open'))->firstWhere('entry.id', $e->id), ['ask' => 1, 'quiet_days' => 1]);

    // written down today, began twelve days ago
    $late = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-06-05']);
    // over since 1 June; today the athlete says it came back ten days ago
    $back = bodyInjury('2026-05-01', ['resolved' => true, 'resolved_on' => '2026-06-01']);
    $this->postJson("/api/v1/wellness/journal/{$back->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-07'])->assertCreated();
    // an old record, and a row written today about a day long gone
    $told = bodyInjury('2026-05-01');
    $this->postJson("/api/v1/wellness/journal/{$told->id}/followups", ['date' => '2026-05-03', 'rating' => 4])->assertCreated();
    // written late in the evening by the clock of the server, which is already the next day where the athlete lives
    $night = bodyInjury('2026-06-01');
    JournalFollowup::factory()->for($night)->create(['local_date' => '2026-06-05', 'created_at' => '2026-06-09 22:30:00']);
    // written on the day it is about: silence counts from that day
    $plain = bodyInjury('2026-06-01');
    bodyRows($plain, ['2026-06-09', 3]);

    expect($card($late))->toBe(['ask' => null, 'quiet_days' => 0])
        ->and($card($back))->toBe(['ask' => null, 'quiet_days' => 0])
        ->and($card($told))->toBe(['ask' => null, 'quiet_days' => 0])
        ->and($card($night))->toBe(['ask' => 'silent', 'quiet_days' => 7])
        ->and($card($plain))->toBe(['ask' => 'silent', 'quiet_days' => 8])
        ->and($this->getJson("/api/v1/wellness/journal/{$late->id}")->json('ask'))->toBeNull();

    // a week later nothing more was written: now it is a week of silence
    $this->travelTo(CarbonImmutable::parse('2026-06-24 08:00:00', 'UTC'));
    expect($card($late))->toBe(['ask' => 'silent', 'quiet_days' => 7])
        ->and($card($back))->toBe(['ask' => 'silent', 'quiet_days' => 7])
        ->and($card($told))->toBe(['ask' => 'silent', 'quiet_days' => 7])
        ->and($this->getJson("/api/v1/wellness/journal/{$late->id}")->json('ask'))->toBe('silent');
});

it('counts the stretch a record is in, and never the time it stood closed as days nobody wrote about', function () {
    $page = fn (JournalEntry $e) => $this->getJson("/api/v1/wellness/journal/{$e->id}")->assertOk()->json();
    $event = fn (JournalEntry $e, string $kind, string $date) => JournalFollowup::factory()->for($e)->{$kind}()->create(['local_date' => $date, 'rating' => null, 'note' => null] + bodyWritten($date));

    // two days in March, over on the third; it came back yesterday
    $knee = bodyInjury('2026-03-01');
    bodyRows($knee, ['2026-03-01', 5], ['2026-03-02', 3]);
    $event($knee, 'closed', '2026-03-03');
    $event($knee, 'reopened', '2026-06-16');

    $open = $page($knee);
    expect($open['stats'])->toBe(['logs' => 2, 'rated_days' => 2, 'empty_days' => 0, 'peak' => 5])
        ->and($open['entry'])->toMatchArray(['day' => 2, 'followups' => 4, 'resolved' => false])
        ->and(collect($this->getJson('/api/v1/wellness/body')->json('open'))->firstWhere('entry.id', $knee->id)['entry']['day'])->toBe(2)
        ->and(collect($this->getJson('/api/v1/wellness/journal?from=2026-06-10')->json('open_before'))->firstWhere('id', $knee->id)['day'])->toBe(2);

    // over again today: the second stretch lasted two days, and the months between are still not empty days
    $this->postJson("/api/v1/wellness/journal/{$knee->id}/followups", ['kind' => 'closed', 'date' => F::TODAY])->assertCreated()->assertJsonPath('entry.day', 2);
    expect($page($knee)['stats']['empty_days'])->toBe(0)
        ->and(collect($this->getJson('/api/v1/wellness/journal/closed')->json('entries'))->firstWhere('id', $knee->id)['day'])->toBe(2);

    // each stretch keeps its own empty days: 2 June in the first, and 11, 13, 14, 15 and 16 June in the second;
    // a row written later about one of the closed days (5 June) changes nothing
    $calf = bodyInjury('2026-06-01');
    bodyRows($calf, ['2026-06-01', 4]);
    $event($calf, 'closed', '2026-06-03');
    $event($calf, 'reopened', '2026-06-10');
    bodyRows($calf, ['2026-06-12', 2]);
    expect($page($calf)['stats']['empty_days'])->toBe(6)->and($page($calf)['entry']['day'])->toBe(8);
    bodyRows($calf, ['2026-06-05', 1]);
    expect($page($calf)['stats'])->toBe(['logs' => 3, 'rated_days' => 3, 'empty_days' => 6, 'peak' => 4]);

    // closed and back on the same day: nothing lies between, every day without a row counts
    $shin = bodyInjury('2026-06-01');
    bodyRows($shin, ['2026-06-01', 4]);
    $event($shin, 'closed', '2026-06-05');
    $event($shin, 'reopened', '2026-06-05');
    expect($page($shin)['stats']['empty_days'])->toBe(14)->and($page($shin)['entry']['day'])->toBe(13);
});

it('counts a reopening that says how the day was as a row written about it, and one that only reopens not', function () {
    $logs = fn (JournalEntry $e) => $this->getJson("/api/v1/wellness/journal/{$e->id}")->assertOk()->json('stats.logs');
    $back = fn (JournalEntry $e, array $said) => JournalFollowup::factory()->for($e)->reopened()
        ->create(['local_date' => '2026-06-16', 'rating' => null, 'training' => null, 'symptoms' => null, 'note' => null, ...$said] + bodyWritten('2026-06-16'));
    $closed = function (string $type = 'injury'): JournalEntry {
        $entry = bodyInjury('2026-06-01', ['type' => $type]);
        bodyRows($entry, ['2026-06-01', 4]);
        JournalFollowup::factory()->for($entry)->closed()->create(['local_date' => '2026-06-03', 'note' => 'Rest helped.'] + bodyWritten('2026-06-03'));

        return $entry;
    };

    $silent = $closed();
    $back($silent, []);
    $rated = $closed();
    $back($rated, ['rating' => 2]);
    $told = $closed();
    $back($told, ['note' => 'Back after the race.']);
    $trained = $closed();
    $back($trained, ['training' => 'felt_it']);
    $ill = $closed('illness');
    $back($ill, ['symptoms' => ['cough']]);

    // the closing's note is never a row about a day
    expect($logs($silent))->toBe(1)
        ->and($logs($rated))->toBe(2)
        ->and($logs($told))->toBe(2)
        ->and($logs($trained))->toBe(2)
        ->and($logs($ill))->toBe(2);
});

it('lists the diary by day: the check-in, rows on their dates, a note by itself, an injury only when no row opens it, never a weight', function () {
    $at = fn (string $time) => ['created_at' => "2026-06-16 {$time}", 'updated_at' => "2026-06-16 {$time}"];
    $knee = bodyInjury('2026-06-15', ['area' => 'knee', 'side' => 'left', 'label' => 'Knee'] + $at('09:00:00'));
    $opening = JournalFollowup::factory()->for($knee)->create(['local_date' => '2026-06-15', 'rating' => 5, 'note' => 'Began here.'] + $at('09:00:00'));
    $later = JournalFollowup::factory()->for($knee)->create(['local_date' => '2026-06-15', 'rating' => 4] + $at('20:00:00'));
    $next = JournalFollowup::factory()->for($knee)->create(['local_date' => '2026-06-16', 'rating' => 3] + $at('21:00:00'));
    $bare = bodyInjury('2026-06-15', ['label' => 'No row yet'] + $at('10:00:00'));
    $note = JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-15', 'label' => 'A note', 'note' => 'Slept badly.'] + $at('08:00:00'));
    JournalEntry::factory()->for($this->user)->weight()->create(['local_date' => '2026-06-15']);
    // a record whose first row is on a later day: the entry stands on its own date, the row on its
    $late = bodyInjury('2026-06-14', ['label' => 'First row later'] + $at('07:00:00'));
    $lateRow = JournalFollowup::factory()->for($late)->create(['local_date' => '2026-06-16', 'rating' => 2] + $at('07:30:00'));
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-16', 'sleep_s' => 25200, 'weight_kg' => 72.4, 'mood' => null]);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-13', 'weight_kg' => 72.6]);

    $body = $this->getJson('/api/v1/wellness/body')->assertOk()->json();
    $days = collect($body['days'])->keyBy('date');
    $shape = fn (array $items) => array_map(fn (array $i) => $i['kind'] === 'followup' ? ['followup', $i['followup']['id']] : ['entry', $i['entry']['id']], $items);

    expect($body)->toMatchArray(['today' => F::TODAY, 'from' => '2026-06-04', 'to' => F::TODAY])
        // only days that hold something, newest first; today holds nothing yet
        ->and($days->keys()->all())->toBe(['2026-06-16', '2026-06-15', '2026-06-14', '2026-06-13'])
        // in the order written
        ->and($shape($days['2026-06-16']['items']))->toBe([['followup', $lateRow->id], ['followup', $next->id]])
        ->and($shape($days['2026-06-15']['items']))->toBe([['entry', $note->id], ['followup', $opening->id], ['entry', $bare->id], ['followup', $later->id]])
        ->and($shape($days['2026-06-14']['items']))->toBe([['entry', $late->id]])
        ->and($days['2026-06-13']['items'])->toBe([]);

    // the check-in of the day as the check-in screen shows it; a morning with only a weight is still a record
    expect($days['2026-06-16']['checkin'])->toMatchArray(['date' => '2026-06-16', 'sleep_s' => 25200, 'weight_kg' => 72.4, 'mood' => null])
        ->and($days['2026-06-16']['checkin'])->toHaveKeys(['composite', 'answered', 'of', 'version', 'flags'])
        ->and($days['2026-06-15']['checkin'])->toBeNull()
        ->and($days['2026-06-13']['checkin']['weight_kg'])->toEqual(72.6);

    // a row names its record, and only the record's first row on its own date opens it
    $first = $days['2026-06-15']['items'][1];
    expect($first['followup'])->toMatchArray(['id' => $opening->id, 'entry_id' => $knee->id, 'opens' => true, 'rating' => 5, 'note' => 'Began here.'])
        ->and($first['entry'])->toBe(['id' => $knee->id, 'type' => 'injury', 'area' => 'knee', 'side' => 'left', 'label' => 'Knee', 'resolved' => false])
        ->and($days['2026-06-15']['items'][3]['followup']['opens'])->toBeFalse()
        ->and($days['2026-06-16']['items'][0]['followup']['opens'])->toBeFalse()
        ->and($days['2026-06-15']['items'][2]['entry'])->toMatchArray(['id' => $bare->id, 'followups' => 0, 'last' => null, 'day' => 3])
        ->and($days['2026-06-15']['items'][0]['entry'])->toMatchArray(['type' => 'note', 'note' => 'Slept badly.', 'day' => null]);
});

it('shows a closing and a reopening as rows of their day, also of a record that began before the window', function () {
    $old = bodyInjury('2026-03-01', ['label' => 'From March']);
    bodyRows($old, ['2026-03-01', 4]);
    $this->postJson("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'closed', 'date' => '2026-06-10', 'note' => 'Gone.'])->assertCreated();
    $this->postJson("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-12', 'rating' => 3])->assertCreated();
    $this->postJson("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'closed', 'date' => '2026-06-15'])->assertCreated();

    $body = $this->getJson('/api/v1/wellness/body')->assertOk()->json();
    $items = collect($body['days'])->flatMap(fn ($d) => $d['items']);

    expect($body['open'])->toBe([])
        ->and($body['closed'])->toBe(['count' => 1])
        ->and($items->map(fn ($i) => [$i['followup']['date'], $i['followup']['kind'], $i['followup']['rating'], $i['entry']['resolved']])->all())
        ->toBe([['2026-06-15', 'closed', null, true], ['2026-06-12', 'reopened', 3, true], ['2026-06-10', 'closed', null, true]])
        ->and($items->pluck('entry.label')->unique()->all())->toBe(['From March'])
        ->and($body['older'])->toBeTrue();
});

it('reads the window it is asked for, clamps it, and says whether anything lies before it', function () {
    $window = fn (string $query) => array_values(array_intersect_key($this->getJson("/api/v1/wellness/body{$query}")->assertOk()->json(), ['from' => 1, 'to' => 1, 'older' => 1]));

    expect($window(''))->toBe(['2026-06-04', F::TODAY, false])
        ->and($window('?from=2026-05-07'))->toBe(['2026-05-07', F::TODAY, false])
        ->and($window('?from=2026-05-01&to=2026-05-31'))->toBe(['2026-05-01', '2026-05-31', false])
        // at most 400 days: `to` stays, `from` moves
        ->and($window('?from=2020-01-01'))->toBe(['2025-05-14', F::TODAY, false])
        // what cannot be read falls back; the diary never runs past today
        ->and($window('?from=soon&to=2026-13-01'))->toBe(['2026-06-04', F::TODAY, false])
        ->and($window('?from=2026-06-10&to=2026-06-01'))->toBe(['2026-05-19', '2026-06-01', false])
        ->and($window('?to=2026-07-01'))->toBe(['2026-06-04', F::TODAY, false]);

    // older: a check-in, a row or an entry before `from`; a weight alone is not the diary's
    JournalEntry::factory()->for($this->user)->weight()->create(['local_date' => '2026-06-01']);
    expect($window('')[2])->toBeFalse();
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-03']);
    expect($window('')[2])->toBeTrue()->and($window('?from=2026-06-03')[2])->toBeFalse();
    $injury = bodyInjury('2026-05-20');
    bodyRows($injury, ['2026-06-10', 2]);
    expect($window('?from=2026-06-03')[2])->toBeTrue()->and($window('?from=2026-05-20')[2])->toBeFalse();

    // days outside the window are not listed
    expect(array_column($this->getJson('/api/v1/wellness/body?from=2026-06-11')->json('days'), 'date'))->toBe([])
        ->and(array_column($this->getJson('/api/v1/wellness/body?from=2026-06-01')->json('days'), 'date'))->toBe(['2026-06-10', '2026-06-03']);
});

it('reads the page with the same number of queries whatever it holds', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/wellness/body?from=2026-05-01')->assertOk();
        $this->getJson('/api/v1/wellness/journal?from=2026-05-01')->assertOk();
        $this->getJson('/api/v1/wellness/journal/closed')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = bodyInjury('2026-06-10');
    bodyRows($one, ['2026-06-10', 3]);
    bodyInjury('2026-05-10', ['resolved' => true, 'resolved_on' => '2026-05-12']);
    $few = $count();

    foreach (range(1, 6) as $i) {
        $more = bodyInjury('2026-06-0'.$i, ['resolved' => $i % 2 === 0, 'resolved_on' => $i % 2 === 0 ? '2026-06-1'.$i : null]);
        bodyRows($more, ['2026-06-0'.$i, $i], ['2026-06-10', $i]);
        JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-0'.$i]);
        WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-0'.$i]);
    }

    expect($count())->toBe($few);
});

it('lists the closed records, the newest closing first and those without a date last', function () {
    $may = bodyInjury('2026-05-01', ['resolved' => true, 'resolved_on' => '2026-05-20', 'label' => 'May']);
    $june = JournalEntry::factory()->for($this->user)->illness()->create(['local_date' => '2026-06-01', 'resolved' => true, 'resolved_on' => '2026-06-05']);
    $undatedOld = bodyInjury('2026-01-10', ['resolved' => true, 'label' => 'Undated, older']);
    $undatedNew = bodyInjury('2026-02-10', ['resolved' => true, 'label' => 'Undated, newer']);
    bodyInjury('2026-06-10'); // open
    JournalEntry::factory()->for($this->user)->create(['resolved' => true, 'resolved_on' => '2026-06-16']); // a note is not a record
    bodyRows($may, ['2026-05-01', 6], ['2026-05-19', 1]);

    $closed = $this->getJson('/api/v1/wellness/journal/closed')->assertOk()->json();

    expect($closed['today'])->toBe(F::TODAY)
        ->and(array_column($closed['entries'], 'id'))->toBe([$june->id, $may->id, $undatedNew->id, $undatedOld->id])
        ->and($closed['entries'][0])->toMatchArray(['type' => 'illness', 'day' => 5, 'followups' => 0, 'last' => null])
        ->and($closed['entries'][1])->toMatchArray(['day' => 20, 'followups' => 2, 'last' => ['date' => '2026-05-19', 'rating' => 1]])
        ->and($closed['entries'][2]['day'])->toBeNull()
        ->and($this->getJson('/api/v1/wellness/body')->json('closed.count'))->toBe(4);

    // the journal's own list carries the same fields
    $listed = collect($this->getJson('/api/v1/wellness/journal?from=2026-05-01&type=injury')->assertOk()->json('entries'))->firstWhere('id', $may->id);
    expect($listed)->toMatchArray(['side' => null, 'ask_after' => null, 'followups' => 2, 'last' => ['date' => '2026-05-19', 'rating' => 1], 'day' => 20]);
    expect(collect($this->getJson('/api/v1/wellness/journal?from=2026-06-15')->json('open_before'))->pluck('day')->all())->toBe([8]);
});

it('shows an entry\'s page: the thread newest first, the bars of its last 28 days, counts over its whole life', function () {
    $knee = bodyInjury('2026-05-10', ['label' => 'Knee']);
    bodyRows($knee,
        ['2026-05-10', 7, ['note' => 'Began.']],
        ['2026-05-12', 5], ['2026-05-12', 8],
        ['2026-06-01', null, ['training' => 'as_planned']],
        ['2026-06-16', 2],
    );

    $page = $this->getJson("/api/v1/wellness/journal/{$knee->id}")->assertOk()->json();

    expect(array_keys($page))->toBe(['today', 'entry', 'thread', 'series', 'stats', 'ask', 'scale', 'trainings', 'symptoms', 'sides'])
        ->and($page['entry'])->toMatchArray(['id' => $knee->id, 'followups' => 5, 'day' => 39, 'last' => ['date' => '2026-06-16', 'rating' => 2]])
        ->and(array_column($page['thread'], 'date'))->toBe(['2026-06-16', '2026-06-01', '2026-05-12', '2026-05-12', '2026-05-10'])
        ->and(array_column($page['thread'], 'rating'))->toBe([2, null, 8, 5, 7])
        ->and(array_column($page['thread'], 'opens'))->toBe([false, false, false, false, true])
        ->and($page['series'])->toHaveCount(28)
        ->and($page['series'][0])->toBe(['date' => '2026-05-21', 'rating' => null])
        ->and($page['series'][26])->toBe(['date' => '2026-06-16', 'rating' => 2])
        ->and($page['series'][27])->toBe(['date' => F::TODAY, 'rating' => null])
        // 10 May to 16 June is 38 days, four of them written; today is still to be written
        ->and($page['stats'])->toBe(['logs' => 5, 'rated_days' => 3, 'empty_days' => 34, 'peak' => 8])
        ->and($page['ask'])->toBeNull()
        ->and($page['scale'])->toBe(['min' => 0, 'max' => 10]);

    // closed: the bars end on the day it was over, and that day counts
    $this->postJson("/api/v1/wellness/journal/{$knee->id}/followups", ['kind' => 'closed', 'date' => '2026-06-16', 'note' => 'Over.'])->assertCreated();
    $closed = $this->getJson("/api/v1/wellness/journal/{$knee->id}")->assertOk()->json();
    expect($closed['series'])->toHaveCount(28)
        ->and($closed['series'][27])->toBe(['date' => '2026-06-16', 'rating' => 2])
        ->and($closed['thread'][0])->toMatchArray(['kind' => 'closed', 'note' => 'Over.', 'date' => '2026-06-16'])
        ->and($closed['stats'])->toBe(['logs' => 5, 'rated_days' => 3, 'empty_days' => 34, 'peak' => 8])
        ->and($closed['entry'])->toMatchArray(['resolved' => true, 'day' => 38]);

    // a short record: never a bar before it began; one closed without a date ends on its newest row
    $short = bodyInjury('2026-06-14', ['resolved' => true]);
    bodyRows($short, ['2026-06-14', 3], ['2026-06-15', 0]);
    $page = $this->getJson("/api/v1/wellness/journal/{$short->id}")->assertOk()->json();
    expect($page['series'])->toBe([['date' => '2026-06-14', 'rating' => 3], ['date' => '2026-06-15', 'rating' => 0]])
        ->and($page['stats'])->toBe(['logs' => 2, 'rated_days' => 2, 'empty_days' => 0, 'peak' => 3])
        ->and($page['entry']['day'])->toBeNull();

    // nothing rated: no peak, and no zero in its place
    $quiet = bodyInjury('2026-06-15');
    expect($this->getJson("/api/v1/wellness/journal/{$quiet->id}")->json('stats'))->toBe(['logs' => 0, 'rated_days' => 0, 'empty_days' => 2, 'peak' => null]);

    // a note has a page too, without a thread
    $note = JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-15', 'note' => 'Words.']);
    $page = $this->getJson("/api/v1/wellness/journal/{$note->id}")->assertOk()->json();
    expect($page['entry'])->toMatchArray(['type' => 'note', 'note' => 'Words.', 'followups' => 0, 'day' => null])
        ->and([$page['thread'], $page['series'], $page['ask']])->toBe([[], [], null])
        ->and($page['stats'])->toBe(['logs' => 0, 'rated_days' => 0, 'empty_days' => 0, 'peak' => null]);
});
