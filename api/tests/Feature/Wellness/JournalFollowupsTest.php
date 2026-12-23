<?php

use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The rows under an injury or an illness: a log says something about one day (a rating 0-10,
| training, symptoms, a note), `closed` ends the record and `reopened` continues it. The entry's
| resolved / resolved_on is the state and moves with those two in one write. Created once per
| client_id, edited field by field (409 when stale), deleted; another user's entry or row is a
| 404. Today is 2026-06-17.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->actingAs($this->user);
    $this->injury = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-06-10']);
    $this->url = "/api/v1/wellness/journal/{$this->injury->id}/followups";
});

/** POST a row under the entry at $url. */
function followup(string $url, array $body): TestResponse
{
    return test()->postJson($url, $body);
}

it('writes a row once per client_id and answers it with its entry', function () {
    $body = ['client_id' => 'f-11111111', 'date' => '2026-06-12', 'rating' => 4, 'training' => 'felt_it', 'note' => '  Tight on the stairs.  '];
    $made = followup($this->url, $body)->assertCreated()->json();

    expect($made['replayed'])->toBeFalse()
        ->and($made['followup'])->toMatchArray([
            'entry_id' => $this->injury->id, 'client_id' => 'f-11111111', 'version' => 1, 'date' => '2026-06-12', 'kind' => 'log',
            'rating' => 4, 'training' => 'felt_it', 'symptoms' => [], 'note' => 'Tight on the stairs.', 'opens' => false,
        ])
        ->and($made['followup']['updated_at'])->toBeString()
        ->and($made['entry'])->toMatchArray(['id' => $this->injury->id, 'followups' => 1, 'last' => ['date' => '2026-06-12', 'rating' => 4],
            'day' => 8, 'resolved' => false, 'version' => 1]);

    // the same key again: the row it made, nothing new, whatever the body says now
    $again = followup($this->url, ['rating' => 9] + $body)->assertOk()->json();
    expect($again['replayed'])->toBeTrue()
        ->and($again['followup']['id'])->toBe($made['followup']['id'])
        ->and($again['followup']['rating'])->toBe(4)
        ->and(JournalFollowup::query()->count())->toBe(1);

    // a key belongs to the user, not to the entry: it cannot make a second row elsewhere
    $other = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-06-10']);
    followup("/api/v1/wellness/journal/{$other->id}/followups", $body)->assertStatus(422)->assertJsonPath('errors.client_id.0', 'taken');

    // without a date the row is about today; several rows a day are fine
    followup($this->url, ['note' => 'Morning.'])->assertCreated()->assertJsonPath('followup.date', F::TODAY);
    followup($this->url, ['note' => 'Evening.'])->assertCreated()->assertJsonPath('entry.followups', 3);
});

it('refuses a row that says nothing, says what it may not, or stands on a day it cannot', function () {
    $refused = fn (array $body, string $field, string $code) => expect(followup($this->url, $body)->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->json('errors'))->toBe([$field => [$code]]);

    $refused(['date' => '2026-06-12'], 'followup', 'empty');
    $refused(['date' => '2026-06-12', 'note' => '   ', 'symptoms' => []], 'followup', 'empty');
    $refused(['date' => '2026-06-12', 'rating' => 11], 'rating', 'between');
    $refused(['date' => '2026-06-12', 'rating' => -1], 'rating', 'between');
    $refused(['date' => '2026-06-12', 'rating' => 2.5], 'rating', 'integer');
    $refused(['date' => '2026-06-12', 'rating' => true], 'rating', 'integer');
    $refused(['date' => '2026-06-12', 'training' => 'walked'], 'training', 'in');
    $refused(['date' => '2026-06-12', 'symptoms' => ['fever', 'plague']], 'symptoms.1', 'in');
    $refused(['date' => '2026-06-12', 'symptoms' => 'fever'], 'symptoms', 'array');
    $refused(['date' => '12.6.2026', 'rating' => 2], 'date', 'date_format');
    $refused(['date' => '2026-06-12', 'rating' => 2, 'kind' => 'paused'], 'kind', 'in');
    $refused(['date' => '2026-06-12', 'rating' => 2, 'client_id' => 'short'], 'client_id', 'regex');
    // symptoms belong to an illness
    $refused(['date' => '2026-06-12', 'symptoms' => ['fever']], 'symptoms', 'illness_only');
    // not ahead of today, not before the record began
    $refused(['date' => '2026-06-18', 'rating' => 2], 'date', 'future_date');
    $refused(['date' => '2026-06-09', 'rating' => 2], 'date', 'before_start');

    // a note has no thread, and neither has a weight
    $note = JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-10']);
    $weight = JournalEntry::factory()->for($this->user)->weight()->create(['local_date' => '2026-06-10']);
    foreach ([$note, $weight] as $entry) {
        followup("/api/v1/wellness/journal/{$entry->id}/followups", ['date' => '2026-06-12', 'rating' => 2])
            ->assertStatus(422)->assertJsonPath('errors.entry.0', 'no_thread');
    }

    expect(JournalFollowup::query()->count())->toBe(0);
});

it('takes symptoms under an illness, in a fixed order, and a rating of 0 as a rating', function () {
    $illness = JournalEntry::factory()->for($this->user)->illness()->create(['local_date' => '2026-06-14']);
    $row = followup("/api/v1/wellness/journal/{$illness->id}/followups", ['date' => '2026-06-15', 'rating' => 0, 'symptoms' => ['cough', 'fever']])
        ->assertCreated()->json();

    expect($row['followup']['symptoms'])->toBe(['fever', 'cough'])
        ->and($row['followup']['rating'])->toBe(0)
        ->and($row['entry']['last'])->toBe(['date' => '2026-06-15', 'rating' => 0]);
});

it('closes the record with a date and a note, and the entry with it', function () {
    followup($this->url, ['date' => '2026-06-12', 'rating' => 3])->assertCreated();
    $this->patchJson("/api/v1/wellness/journal/{$this->injury->id}", ['ask_after' => '2026-06-20'])->assertOk()->assertJsonPath('entry.version', 2);

    // a closing says it in words only, and cannot stand outside the record's days
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-15', 'rating' => 0])->assertStatus(422)->assertJsonPath('errors.rating.0', 'prohibited');
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-15', 'training' => 'none'])->assertStatus(422)->assertJsonPath('errors.training.0', 'prohibited');
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-09'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_start');
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-18'])->assertStatus(422)->assertJsonPath('errors.date.0', 'future_date');

    $closed = followup($this->url, ['client_id' => 'f-close-01', 'kind' => 'closed', 'date' => '2026-06-15', 'note' => 'Rest helped.'])->assertCreated()->json();
    expect($closed['followup'])->toMatchArray(['kind' => 'closed', 'date' => '2026-06-15', 'note' => 'Rest helped.', 'rating' => null])
        ->and($closed['entry'])->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-15', 'ask_after' => null, 'version' => 3,
            'followups' => 2, 'day' => 6]);

    // the replay of the closing answers it, though the record is closed by now
    followup($this->url, ['client_id' => 'f-close-01', 'kind' => 'closed', 'date' => '2026-06-15'])->assertOk()
        ->assertJsonPath('replayed', true)->assertJsonPath('followup.id', $closed['followup']['id']);
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-16'])->assertStatus(422)->assertJsonPath('errors.kind.0', 'already_closed');

    // a closed record takes a log only up to the day it was over
    followup($this->url, ['date' => '2026-06-16', 'rating' => 1])->assertStatus(422)->assertJsonPath('errors.date.0', 'after_closed');
    followup($this->url, ['date' => '2026-06-15', 'rating' => 0])->assertCreated();
    expect(JournalFollowup::query()->where('kind', 'closed')->count())->toBe(1);
});

it('reopens the same record, with what it felt like when it came back', function () {
    followup($this->url, ['date' => '2026-06-12', 'kind' => 'reopened'])->assertStatus(422)->assertJsonPath('errors.kind.0', 'not_closed');
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-14'])->assertCreated();

    followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-13'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_closed');
    $back = followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-16', 'rating' => 5, 'training' => 'shortened', 'note' => 'Back on the long run.'])
        ->assertCreated()->json();

    expect($back['followup'])->toMatchArray(['kind' => 'reopened', 'date' => '2026-06-16', 'rating' => 5, 'training' => 'shortened'])
        ->and($back['entry'])->toMatchArray(['resolved' => false, 'resolved_on' => null, 'ask_after' => null, 'followups' => 2,
            'last' => ['date' => '2026-06-16', 'rating' => 5], 'day' => 2]) // the second day since it came back
        ->and(JournalFollowup::query()->orderBy('id')->pluck('kind')->map->value->all())->toBe(['closed', 'reopened']);

    // closing again cannot be dated before it came back
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-15'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-17'])->assertCreated()->assertJsonPath('entry.resolved_on', '2026-06-17')
        ->assertJsonPath('entry.day', 2);
});

it('gives a record that was closed without a row its closing before it reopens', function () {
    // closed by an edit of the entry itself, which writes no row
    $old = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-05-01', 'resolved' => true, 'resolved_on' => '2026-05-20']);
    $undated = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-05-01', 'resolved' => true]);

    $back = followup("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-16', 'rating' => 3])->assertCreated()->json();
    $rows = JournalFollowup::query()->where('journal_entry_id', $old->id)->orderBy('id')->get();
    expect($rows->map(fn ($r) => [$r->kind->value, $r->local_date->format('Y-m-d'), $r->rating, $r->client_id])->all())
        ->toBe([['closed', '2026-05-20', null, null], ['reopened', '2026-06-16', 3, null]])
        ->and($back['entry'])->toMatchArray(['resolved' => false, 'resolved_on' => null, 'followups' => 2])
        ->and($back['followup']['id'])->toBe($rows[1]->id);

    // one closed without a date has nothing to make that row from
    followup("/api/v1/wellness/journal/{$undated->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-16'])->assertCreated();
    expect(JournalFollowup::query()->where('journal_entry_id', $undated->id)->pluck('kind')->map->value->all())->toBe(['reopened']);

    // closed again, reopened again: the closing is there already and is not written twice
    followup("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'closed', 'date' => '2026-06-16'])->assertCreated();
    followup("/api/v1/wellness/journal/{$old->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-17'])->assertCreated();
    expect(JournalFollowup::query()->where('journal_entry_id', $old->id)->orderBy('id')->pluck('kind')->map->value->all())
        ->toBe(['closed', 'reopened', 'closed', 'reopened']);
});

it('edits a row field by field, refuses a stale version, and never changes its kind', function () {
    $row = followup($this->url, ['date' => '2026-06-12', 'rating' => 4, 'training' => 'felt_it', 'note' => 'First.'])->assertCreated()->json('followup');
    $one = "{$this->url}/{$row['id']}";

    $edit = $this->patchJson($one, ['rating' => 6, 'training' => null, 'version' => 1])->assertOk()->json();
    expect($edit['followup'])->toMatchArray(['rating' => 6, 'training' => null, 'note' => 'First.', 'date' => '2026-06-12', 'version' => 2])
        ->and($edit['entry']['last'])->toBe(['date' => '2026-06-12', 'rating' => 6])
        ->and($edit)->not->toHaveKey('replayed');

    $this->patchJson($one, ['rating' => 1, 'version' => 1])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('version', 2)->assertJsonPath('current.rating', 6)->assertJsonPath('current.id', $row['id']);
    // nothing changed: the version stays
    $this->patchJson($one, ['rating' => 6, 'version' => 2])->assertOk()->assertJsonPath('followup.version', 2);

    $this->patchJson($one, ['kind' => 'closed'])->assertStatus(422)->assertJsonPath('errors.kind.0', 'immutable');
    $this->patchJson($one, ['kind' => 'log', 'note' => 'Second.'])->assertOk()->assertJsonPath('followup.note', 'Second.');
    $this->patchJson($one, ['rating' => null, 'note' => null])->assertStatus(422)->assertJsonPath('errors.followup.0', 'empty');
    $this->patchJson($one, ['rating' => 12])->assertStatus(422)->assertJsonPath('errors.rating.0', 'between');
    $this->patchJson($one, ['symptoms' => ['cough']])->assertStatus(422)->assertJsonPath('errors.symptoms.0', 'illness_only');
    $this->patchJson($one, ['date' => '2026-06-18'])->assertStatus(422)->assertJsonPath('errors.date.0', 'future_date');
    $this->patchJson($one, ['date' => '2026-06-09'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_start');
    $this->patchJson($one, ['date' => '2026-06-11'])->assertOk()->assertJsonPath('followup.date', '2026-06-11')->assertJsonPath('followup.version', 4);
});

it('moves the entry\'s closing date with its closing row, and keeps the events in order', function () {
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-12'])->assertCreated();
    $reopened = followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-14'])->assertCreated()->json('followup');
    $closed = followup($this->url, ['kind' => 'closed', 'date' => '2026-06-15', 'note' => 'Over.'])->assertCreated()->json();
    expect($closed['entry'])->toMatchArray(['resolved_on' => '2026-06-15', 'version' => 4]);
    $one = "{$this->url}/{$closed['followup']['id']}";

    $moved = $this->patchJson($one, ['date' => '2026-06-16', 'version' => 1])->assertOk()->json();
    expect($moved['followup'])->toMatchArray(['date' => '2026-06-16', 'note' => 'Over.', 'version' => 2])
        ->and($moved['entry'])->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-16', 'version' => 5, 'day' => 3]);

    // a closing still says nothing but words, and stays after the reopening before it
    $this->patchJson($one, ['rating' => 0])->assertStatus(422)->assertJsonPath('errors.rating.0', 'prohibited');
    $this->patchJson($one, ['date' => '2026-06-13'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');
    $this->patchJson("{$this->url}/{$reopened['id']}", ['date' => '2026-06-17'])->assertStatus(422)->assertJsonPath('errors.date.0', 'out_of_order');
    $this->patchJson("{$this->url}/{$reopened['id']}", ['date' => '2026-06-11'])->assertStatus(422)->assertJsonPath('errors.date.0', 'out_of_order');

    // an older closing is history: moving it leaves the entry alone, and it stays before the reopening after it
    $first = JournalFollowup::query()->where('kind', 'closed')->orderBy('id')->first();
    $this->patchJson("{$this->url}/{$first->id}", ['date' => '2026-06-15'])->assertStatus(422)->assertJsonPath('errors.date.0', 'out_of_order');
    $this->patchJson("{$this->url}/{$first->id}", ['date' => '2026-06-13'])->assertOk()->assertJsonPath('entry.resolved_on', '2026-06-16')
        ->assertJsonPath('entry.version', 5);
});

it('refuses a closing dated before what is already written', function () {
    followup($this->url, ['date' => '2026-06-12', 'rating' => 3])->assertCreated();
    followup($this->url, ['date' => '2026-06-15', 'rating' => 1])->assertCreated();

    // a new closing: not before the newest log, the same day is fine
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-14'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');
    expect($this->injury->refresh()->resolved)->toBeFalse();
    $closed = followup($this->url, ['kind' => 'closed', 'date' => '2026-06-15'])->assertCreated()->assertJsonPath('entry.resolved_on', '2026-06-15')->json('followup');
    $one = "{$this->url}/{$closed['id']}";

    // moving it: the same rule, and the entry's date stays where the refused move left it
    $this->patchJson($one, ['date' => '2026-06-14'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');
    expect($this->injury->refresh()->resolved_on->format('Y-m-d'))->toBe('2026-06-15');
    $this->patchJson($one, ['date' => '2026-06-16', 'note' => 'Over.'])->assertOk()->assertJsonPath('entry.resolved_on', '2026-06-16');
    $this->patchJson($one, ['date' => '2026-06-15'])->assertOk()->assertJsonPath('entry.resolved_on', '2026-06-15');
    // an edit that leaves the date alone is not judged by it
    $this->patchJson($one, ['note' => 'Over, really.'])->assertOk()->assertJsonPath('followup.date', '2026-06-15');

    // it came back with a row; the next closing cannot stand before that
    followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-16', 'rating' => 4])->assertCreated();
    followup($this->url, ['date' => '2026-06-17', 'rating' => 2])->assertCreated();
    followup($this->url, ['kind' => 'closed', 'date' => '2026-06-16'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');

    // the older closing is held by what stood on or before it, not by what was written after it came back
    $this->patchJson($one, ['date' => '2026-06-13'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_logs');
    $this->patchJson($one, ['date' => '2026-06-16'])->assertOk()->assertJsonPath('followup.date', '2026-06-16')->assertJsonPath('entry.resolved', false);
    followup($this->url, ['kind' => 'closed', 'date' => F::TODAY])->assertCreated()->assertJsonPath('entry.resolved_on', F::TODAY);
});

it('deletes a log always, and a closing or a reopening only while it is the newest of them', function () {
    $log = followup($this->url, ['date' => '2026-06-11', 'rating' => 2])->assertCreated()->json('followup');
    $closed = followup($this->url, ['kind' => 'closed', 'date' => '2026-06-12'])->assertCreated()->json('followup');
    $reopened = followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-14'])->assertCreated()->json('followup');
    $again = followup($this->url, ['kind' => 'closed', 'date' => '2026-06-16'])->assertCreated()->json();
    expect($again['entry'])->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-16', 'followups' => 4]);

    // the older events are what the newer ones stand on
    foreach ([$closed, $reopened] as $older) {
        $this->deleteJson("{$this->url}/{$older['id']}")->assertStatus(422)->assertJsonPath('errors.followup.0', 'not_newest_event');
    }
    expect(JournalFollowup::query()->count())->toBe(4);

    // the newest closing goes: open again, as before it
    $open = $this->deleteJson("{$this->url}/{$again['followup']['id']}")->assertOk()->json();
    expect($open['followup'])->toBeNull()
        ->and($open['entry'])->toMatchArray(['resolved' => false, 'resolved_on' => null, 'followups' => 3, 'version' => 5]);

    // then the reopening: closed again, on the date of the closing that remains
    $back = $this->deleteJson("{$this->url}/{$reopened['id']}")->assertOk()->json();
    expect($back['entry'])->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-12', 'followups' => 2, 'version' => 6]);

    // a log goes whatever the record's state, and the entry's version stays
    $this->deleteJson("{$this->url}/{$log['id']}")->assertOk()->assertJsonPath('entry.followups', 1)->assertJsonPath('entry.version', 6);
    $this->deleteJson("{$this->url}/{$log['id']}")->assertNotFound();
});

it('closes the record again without a date when the reopening that goes had no closing row before it', function () {
    $undated = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-05-01', 'resolved' => true]);
    $url = "/api/v1/wellness/journal/{$undated->id}/followups";
    $reopened = followup($url, ['kind' => 'reopened', 'date' => '2026-06-16'])->assertCreated()->json('followup');

    $this->deleteJson("{$url}/{$reopened['id']}")->assertOk()
        ->assertJsonPath('entry.resolved', true)->assertJsonPath('entry.resolved_on', null)->assertJsonPath('entry.day', null);
});

it('opens a new record with its first row, once', function () {
    $body = ['client_id' => 'j-first-0001', 'type' => 'injury', 'date' => '2026-06-15', 'area' => 'knee', 'side' => 'right', 'label' => 'Knee, outside',
        'first' => ['rating' => 6, 'training' => 'shortened', 'note' => 'Hurt at the seventh kilometre.']];
    $made = $this->postJson('/api/v1/wellness/journal', $body)->assertCreated()->json();

    expect($made['entry'])->toMatchArray(['side' => 'right', 'ask_after' => null, 'followups' => 1, 'last' => ['date' => '2026-06-15', 'rating' => 6], 'day' => 3])
        ->and($made)->not->toHaveKey('followup');
    $row = JournalFollowup::query()->where('journal_entry_id', $made['entry']['id'])->sole();
    expect($row->client_id)->toBe('j-first-0001:1')
        ->and($row->kind->value)->toBe('log')
        ->and($row->local_date->format('Y-m-d'))->toBe('2026-06-15')
        ->and([$row->rating, $row->training->value, $row->note])->toBe([6, 'shortened', 'Hurt at the seventh kilometre.']);

    // a replay answers the entry and writes no second row
    $this->postJson('/api/v1/wellness/journal', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('entry.followups', 1);
    expect(JournalFollowup::query()->count())->toBe(1);

    // a first that holds nothing writes nothing; without a client_id the row has none
    $this->postJson('/api/v1/wellness/journal', ['type' => 'illness', 'date' => '2026-06-16', 'first' => ['note' => ' ', 'symptoms' => []]])
        ->assertCreated()->assertJsonPath('entry.followups', 0)->assertJsonPath('entry.last', null);
    $ill = $this->postJson('/api/v1/wellness/journal', ['type' => 'illness', 'date' => '2026-06-16', 'first' => ['symptoms' => ['throat', 'fever']]])
        ->assertCreated()->json('entry');
    expect(JournalFollowup::query()->where('journal_entry_id', $ill['id'])->sole()->only(['client_id', 'symptoms', 'rating']))
        ->toBe(['client_id' => null, 'symptoms' => ['fever', 'throat'], 'rating' => null]);

    // what it may not hold, and where it may not be: nothing is made
    $count = JournalEntry::query()->count();
    $refused = fn (array $entry, string $field, string $code) => expect($this->postJson('/api/v1/wellness/journal', $entry)->assertStatus(422)
        ->json('errors'))->toBe([$field => [$code]]);
    $refused(['type' => 'note', 'note' => 'x', 'first' => ['rating' => 2]], 'first', 'no_thread');
    $refused(['type' => 'weight', 'value' => 72.5, 'first' => ['note' => 'x']], 'first', 'no_thread');
    $refused(['type' => 'injury', 'first' => ['symptoms' => ['fever']]], 'first.symptoms', 'illness_only');
    $refused(['type' => 'injury', 'first' => ['rating' => 11]], 'first.rating', 'between');
    $refused(['type' => 'injury', 'first' => ['rating' => false]], 'first.rating', 'integer');
    $refused(['type' => 'injury', 'first' => ['training' => 'walked']], 'first.training', 'in');
    $refused(['type' => 'injury', 'first' => 'sore'], 'first', 'array');
    $refused(['type' => 'injury', 'side' => 'front'], 'side', 'in');
    expect(JournalEntry::query()->count())->toBe($count);
});

it('edits an entry\'s side and when to ask again, and keeps an entry with rows an injury on its date', function () {
    $one = "/api/v1/wellness/journal/{$this->injury->id}";
    $edit = $this->patchJson($one, ['side' => 'left', 'ask_after' => '2026-06-24', 'version' => 1])->assertOk()->json('entry');
    expect($edit)->toMatchArray(['side' => 'left', 'ask_after' => '2026-06-24', 'version' => 2]);
    $this->patchJson($one, ['ask_after' => F::TODAY])->assertOk()->assertJsonPath('entry.ask_after', F::TODAY);
    $this->patchJson($one, ['ask_after' => '2026-06-16'])->assertStatus(422)->assertJsonPath('errors.ask_after.0', 'past_date');
    $this->patchJson($one, ['side' => null, 'ask_after' => null])->assertOk()->assertJsonPath('entry.side', null)->assertJsonPath('entry.ask_after', null);
    // a new entry cannot be born snoozed: the key is not read there
    $this->postJson('/api/v1/wellness/journal', ['type' => 'injury', 'ask_after' => '2026-07-01'])->assertCreated()->assertJsonPath('entry.ask_after', null);

    // without rows the type is free, as before
    $this->patchJson($one, ['type' => 'illness'])->assertOk()->assertJsonPath('entry.type', 'illness');
    $this->patchJson($one, ['type' => 'injury'])->assertOk();

    followup($this->url, ['date' => '2026-06-12', 'rating' => 3])->assertCreated();
    $this->patchJson($one, ['type' => 'note'])->assertStatus(422)->assertJsonPath('errors.type.0', 'has_followups');
    $this->patchJson($one, ['type' => 'injury', 'label' => 'Still an injury'])->assertOk()->assertJsonPath('entry.label', 'Still an injury');
    $this->patchJson($one, ['date' => '2026-06-13'])->assertStatus(422)->assertJsonPath('errors.date.0', 'after_followups');
    $this->patchJson($one, ['date' => '2026-06-12'])->assertOk()->assertJsonPath('entry.date', '2026-06-12');

    // resolved / resolved_on through the entry close and open it without writing a row
    $closed = $this->patchJson($one, ['resolved_on' => '2026-06-15'])->assertOk()->json('entry');
    expect($closed)->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-15', 'followups' => 1]);
    $this->patchJson($one, ['resolved' => false])->assertOk()->assertJsonPath('entry.resolved_on', null)->assertJsonPath('entry.followups', 1);

    // deleting the entry takes its rows
    $this->deleteJson($one)->assertOk();
    expect(JournalFollowup::query()->count())->toBe(0);
});

it('takes a resolution date through the entry only up to today and not before the day it came back', function () {
    $one = "/api/v1/wellness/journal/{$this->injury->id}";
    $this->patchJson($one, ['resolved_on' => '2026-06-18'])->assertStatus(422)->assertJsonPath('errors.resolved_on.0', 'future_date');
    $this->patchJson($one, ['resolved_on' => '2026-06-09'])->assertStatus(422)->assertJsonPath('errors.resolved_on.0', 'before_start');
    $this->postJson('/api/v1/wellness/journal', ['type' => 'illness', 'date' => '2026-06-10', 'resolved_on' => '2026-07-01'])
        ->assertStatus(422)->assertJsonPath('errors.resolved_on.0', 'future_date');
    $this->patchJson($one, ['resolved_on' => F::TODAY])->assertOk()->assertJsonPath('entry.resolved_on', F::TODAY)->assertJsonPath('entry.day', 8);

    // closed on the 12th, back on the 14th: the entry cannot say it was over before that
    $this->patchJson($one, ['resolved_on' => '2026-06-12'])->assertOk();
    followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-14'])->assertCreated();
    $this->patchJson($one, ['resolved_on' => '2026-06-13'])->assertStatus(422)->assertJsonPath('errors.resolved_on.0', 'before_reopened');
    expect($this->injury->refresh()->resolved)->toBeFalse();
    $this->patchJson($one, ['resolved_on' => '2026-06-14'])->assertOk()->assertJsonPath('entry.resolved', true)->assertJsonPath('entry.day', 1);
});

it('reads a resolution date that lies ahead of today as today, and lets the record be reopened and edited', function () {
    // an entry that holds such a date already (nothing writes one any more)
    $this->injury->forceFill(['resolved' => true, 'resolved_on' => '2026-06-30'])->save();
    followup($this->url, ['date' => '2026-06-12', 'rating' => 3])->assertCreated();
    $one = "/api/v1/wellness/journal/{$this->injury->id}";

    $page = $this->getJson($one)->assertOk()->json();
    expect($page['entry'])->toMatchArray(['resolved' => true, 'resolved_on' => '2026-06-30', 'day' => 8]) // 10 to 17 June, not to the 30th
        ->and(array_column($page['series'], 'date'))->toBe(['2026-06-10', '2026-06-11', '2026-06-12', '2026-06-13', '2026-06-14', '2026-06-15', '2026-06-16', F::TODAY])
        ->and($page['stats']['empty_days'])->toBe(7)
        ->and($this->getJson('/api/v1/wellness/journal/closed')->json('entries.0.day'))->toBe(8);

    // the stored date is not judged again when other fields are edited, or when it is sent back unchanged
    $this->patchJson($one, ['label' => 'Calf, again'])->assertOk()->assertJsonPath('entry.label', 'Calf, again');
    $this->patchJson($one, ['resolved_on' => '2026-06-30', 'side' => 'left'])->assertOk()->assertJsonPath('entry.side', 'left');
    $this->patchJson($one, ['resolved_on' => '2026-06-29'])->assertStatus(422)->assertJsonPath('errors.resolved_on.0', 'future_date');

    // it came back today: accepted, and the closing it never had is dated today, not in the future
    followup($this->url, ['kind' => 'reopened', 'date' => '2026-06-16'])->assertStatus(422)->assertJsonPath('errors.date.0', 'before_closed');
    followup($this->url, ['kind' => 'reopened', 'date' => F::TODAY, 'rating' => 5])->assertCreated()
        ->assertJsonPath('entry.resolved', false)->assertJsonPath('entry.resolved_on', null)->assertJsonPath('entry.day', 1);
    expect(JournalFollowup::query()->orderBy('id')->get()->map(fn ($r) => [$r->kind->value, $r->local_date->format('Y-m-d')])->all())
        ->toBe([['log', '2026-06-12'], ['closed', F::TODAY], ['reopened', F::TODAY]]);
});

it('answers 404 to another user on every route of an entry and its rows, and changes nothing', function () {
    $other = F::user();
    $theirs = JournalEntry::factory()->for($other)->injury()->create(['local_date' => '2026-06-10', 'label' => 'Theirs']);
    $theirRow = JournalFollowup::factory()->for($theirs)->create(['local_date' => '2026-06-11', 'rating' => 7, 'note' => 'Theirs.']);
    $theirClosed = JournalEntry::factory()->for($other)->injury()->create(['local_date' => '2026-06-05', 'resolved' => true, 'resolved_on' => '2026-06-12', 'label' => 'Theirs, over']);
    JournalFollowup::factory()->for($theirClosed)->closed()->create(['local_date' => '2026-06-12']);
    $mine = followup($this->url, ['date' => '2026-06-11', 'rating' => 2])->assertCreated()->json('followup');
    $their = "/api/v1/wellness/journal/{$theirs->id}";

    $this->getJson($their)->assertNotFound();
    $this->getJson("/api/v1/wellness/journal/{$theirClosed->id}")->assertNotFound();
    $this->postJson("/api/v1/wellness/journal/{$theirClosed->id}/followups", ['kind' => 'reopened', 'date' => '2026-06-13'])->assertNotFound();
    $this->postJson("{$their}/followups", ['date' => '2026-06-12', 'rating' => 1])->assertNotFound();
    $this->postJson("{$their}/followups", ['kind' => 'closed', 'date' => '2026-06-12'])->assertNotFound();
    $this->patchJson("{$their}/followups/{$theirRow->id}", ['rating' => 1])->assertNotFound();
    $this->deleteJson("{$their}/followups/{$theirRow->id}")->assertNotFound();
    // their row under my entry, my row under their entry, and my row under another entry of mine
    $this->patchJson("{$this->url}/{$theirRow->id}", ['rating' => 1])->assertNotFound();
    $this->deleteJson("{$this->url}/{$theirRow->id}")->assertNotFound();
    $this->patchJson("{$their}/followups/{$mine['id']}", ['rating' => 1])->assertNotFound();
    $second = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-06-10']);
    $this->patchJson("/api/v1/wellness/journal/{$second->id}/followups/{$mine['id']}", ['rating' => 9])->assertNotFound();
    $this->deleteJson("/api/v1/wellness/journal/{$second->id}/followups/{$mine['id']}")->assertNotFound();

    // the lists show nothing of theirs: not their open record, not their closed one, not a row of either
    $body = $this->getJson('/api/v1/wellness/body?from=2026-06-01')->assertOk()->json();
    expect(collect($body['open'])->pluck('entry.id')->all())->toEqualCanonicalizing([$this->injury->id, $second->id])
        ->and(collect($body['days'])->flatMap(fn ($d) => $d['items'])->pluck('followup.id')->filter()->values()->all())->toBe([$mine['id']])
        ->and($body['closed'])->toBe(['count' => 0])
        ->and($this->getJson('/api/v1/wellness/journal/closed')->json('entries'))->toBe([]);

    expect(DB::table('journal_followups')->where('id', $theirRow->id)->first())->toMatchObject(['rating' => 7, 'note' => 'Theirs.', 'version' => 1])
        ->and(DB::table('journal_followups')->where('user_id', $other->id)->count())->toBe(2)
        ->and(DB::table('journal_entries')->where('id', $theirClosed->id)->value('resolved'))->toBeTrue()
        ->and(DB::table('journal_entries')->where('id', $theirs->id)->value('resolved'))->toBeFalse()
        ->and(DB::table('journal_followups')->where('id', $mine['id'])->value('rating'))->toBe(2);
});

it('refuses at the database a row under another user\'s entry, and a closing that says more than words', function () {
    $other = F::user();
    $theirs = JournalEntry::factory()->for($other)->injury()->create(['local_date' => '2026-06-10']);
    $state = function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'accepted';
    };

    // my row, their entry: the composite key says no, whoever writes it
    $attach = fn () => (new JournalFollowup)->forceFill(['user_id' => $this->user->id, 'journal_entry_id' => $theirs->id,
        'local_date' => '2026-06-11', 'kind' => 'log', 'rating' => 1])->save();
    expect($state($attach))->toBe('23503');

    $mine = JournalFollowup::factory()->for($this->injury)->create();
    expect($state(fn () => DB::table('journal_followups')->where('id', $mine->id)->update(['journal_entry_id' => $theirs->id])))->toBe('23503')
        ->and($state(fn () => DB::table('journal_followups')->where('id', $mine->id)->update(['kind' => 'closed'])))->toBe('23514')
        ->and($state(fn () => DB::table('journal_followups')->where('id', $mine->id)->update(['rating' => 11])))->toBe('23514')
        ->and($state(fn () => DB::table('journal_followups')->where('id', $mine->id)->update(['symptoms' => '["fever", "plague"]'])))->toBe('23514')
        ->and($state(fn () => DB::table('journal_followups')->where('id', $mine->id)->update(['symptoms' => '["cough", "fever"]'])))->toBe('accepted')
        ->and($state(fn () => DB::table('journal_entries')->where('id', $this->injury->id)->update(['side' => 'front'])))->toBe('23514');
    expect(DB::table('journal_followups')->where('user_id', $other->id)->count())->toBe(0);
});
