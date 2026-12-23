<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Models\Enums\JournalEntryType;
use App\Models\Enums\JournalFollowupKind;
use App\Models\Enums\JournalSymptom;
use App\Models\Enums\JournalTraining;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Support\RowVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The dated rows under an injury or an illness. A `log` is what the athlete wrote about one day:
 * a rating 0-10 (0 no pain or feeling fine, 10 worst), what training was like, symptoms (an
 * illness only), a note; at least one of them, several rows a day allowed. `closed` ends the
 * record on a date with an optional note, `reopened` continues the same record and may carry the
 * first words after it came back.
 *
 * The entry's `resolved` and `resolved_on` are the state and the rows are the story, so a
 * closing or a reopening writes both in one transaction and answers both (each has its own
 * version). Every write locks the entry first: two writes to one record never interleave.
 * Created idempotently by client_id, edited field by field (version, 409 when stale), deleted.
 */
final class Followups
{
    public const RATING_MIN = 0;

    public const RATING_MAX = 10;

    /** What a row may say; `first.*` of a new entry is checked with the same rules. */
    public const FIELD_RULES = [
        'rating' => ['sometimes', 'nullable', 'integer', 'between:0,10'],
        'training' => ['sometimes', 'nullable', 'string', 'in:as_planned,felt_it,shortened,could_not,none'],
        'symptoms' => ['sometimes', 'nullable', 'array', 'max:6'],
        'symptoms.*' => ['string', 'distinct', 'in:fever,throat,nose,cough,stomach,fatigue'],
        'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
    ];

    private const RULES = [
        'kind' => ['sometimes', 'required', 'string', 'in:log,closed,reopened'],
        'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        'version' => ['nullable', 'integer', 'min:1'],
    ] + self::FIELD_RULES;

    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, JournalEntry $entry, array $body): WriteResult
    {
        Input::refuseBooleans($body, ['rating']);
        $data = Input::validate($body, ['client_id' => ClientId::RULE] + self::RULES);
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null && ($existing = self::made($entry, $clientId)) !== null) {
            return self::result(200, $ctx, $existing, true);
        }
        $data['date'] ??= $ctx->today;

        [[$row, $replayed], $raced] = ClientId::once(
            $clientId,
            fn (): array => self::write($ctx, $entry, $data, $clientId),
            fn (string $id): ?array => ($made = self::made($entry, $id)) === null ? null : [$made, true],
        );

        return self::result($replayed || $raced ? 200 : 201, $ctx, $row, $replayed || $raced);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, JournalEntry $entry, JournalFollowup $followup, array $body): WriteResult
    {
        Input::refuseBooleans($body, ['rating']);
        $data = Input::validate($body, self::RULES);

        return DB::transaction(function () use ($ctx, $entry, $followup, $body, $data): WriteResult {
            $parent = self::lock($entry);
            /** @var JournalFollowup $row */
            $row = $parent->followups()->whereKey($followup->getKey())->lockForUpdate()->firstOrFail();
            RowVersion::check($row, $body, fn () => self::view($row, Thread::of($parent)->opening(self::day($parent))));
            if (isset($data['kind']) && $data['kind'] !== $row->kind->value) {
                Input::fail('kind', 'immutable');
            }
            $from = self::day($row);
            $date = (string) ($data['date'] ?? $from);
            $fields = self::fields($data) + self::stored($row);
            self::says($parent, $row->kind, $fields);
            // the newest of the closings and reopenings is the one the entry's state stands on
            $newest = $row->kind->isEvent() ? self::events($parent)->first() : null;
            if ($date !== $from) {
                self::dated($ctx, $parent, $row->kind, $date, $row);
            }

            self::fill($row, ['date' => $date] + $fields);
            RowVersion::save($row);
            if ($date !== $from && $row->kind === JournalFollowupKind::Closed && $parent->resolved && $newest?->is($row)) {
                $parent->resolved_on = $date;
                RowVersion::save($parent);
            }

            return self::result(200, $ctx, $row, null, $parent);
        });
    }

    /**
     * A log goes away by itself. A closing or a reopening only while it is the record's newest
     * event, and the entry returns to the state before it: open again after a closing is removed,
     * closed again (on the date of the closing that remains, when there is one) after a reopening.
     */
    public static function delete(Context $ctx, JournalEntry $entry, JournalFollowup $followup): WriteResult
    {
        return DB::transaction(function () use ($ctx, $entry, $followup): WriteResult {
            $parent = self::lock($entry);
            /** @var JournalFollowup $row */
            $row = $parent->followups()->whereKey($followup->getKey())->lockForUpdate()->firstOrFail();
            if ($row->kind->isEvent()) {
                $events = self::events($parent);
                if (! $events->first()?->is($row)) {
                    Input::fail('followup', 'not_newest_event');
                }
                $row->delete();
                if ($row->kind === JournalFollowupKind::Closed) {
                    $parent->resolved = false;
                    $parent->resolved_on = null;
                } else {
                    $parent->resolved = true;
                    $parent->resolved_on = $events->skip(1)->first(fn (JournalFollowup $e) => $e->kind === JournalFollowupKind::Closed)?->local_date;
                    $parent->ask_after = null;
                }
                RowVersion::save($parent);
            } else {
                $row->delete();
            }

            return new WriteResult(200, ['followup' => null, 'entry' => Journal::view($parent, $ctx->today)]);
        });
    }

    /**
     * The first row of a new entry (`first` of POST /journal): a log on the entry's own date,
     * written in the transaction that makes the entry. Nothing when `first` holds nothing.
     *
     * @param  array<string, mixed>  $first  validated with FIELD_RULES
     */
    public static function open(JournalEntry $entry, array $first, ?string $clientId): void
    {
        $fields = self::fields($first);
        if (! self::holds($fields)) {
            return;
        }
        if (! $entry->isTracked()) {
            Input::fail('first', 'no_thread');
        }
        if (($fields['symptoms'] ?? null) !== null && $entry->type !== JournalEntryType::Illness) {
            Input::fail('first.symptoms', 'illness_only');
        }
        self::add($entry, JournalFollowupKind::Log, self::day($entry), $fields, $clientId === null ? null : ClientId::child($clientId, 1));
    }

    /**
     * A row as the API shows it. `opens` marks the log that is the record's first row, on the
     * entry's own date ($opening: Thread::opening()).
     *
     * @return array<string, mixed>
     */
    public static function view(JournalFollowup $f, ?int $opening): array
    {
        return [
            'id' => (int) $f->getKey(),
            'entry_id' => (int) $f->journal_entry_id,
            'client_id' => $f->client_id,
            'version' => (int) ($f->version ?? 1),
            'date' => self::day($f),
            'kind' => $f->kind->value,
            'rating' => $f->rating,
            'training' => $f->training?->value,
            'symptoms' => array_values((array) ($f->symptoms ?? [])),
            'note' => $f->note,
            'opens' => $opening !== null && $opening === (int) $f->getKey(),
            'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    /**
     * What a row needs to name its record without the whole entry.
     *
     * @return array<string, mixed>
     */
    public static function ref(JournalEntry $e): array
    {
        return [
            'id' => (int) $e->getKey(),
            'type' => $e->type?->value ?? 'note',
            'area' => $e->area,
            'side' => $e->side?->value,
            'label' => $e->label,
            'resolved' => (bool) $e->resolved,
        ];
    }

    /**
     * Inside the create's transaction: the entry locked, the key looked up again (a replay that
     * waited for the lock must answer the row, not be judged against the state that row made),
     * the rules, the row, and the entry's state for a closing or a reopening.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: JournalFollowup, 1: bool} the row and whether it was there already
     */
    private static function write(Context $ctx, JournalEntry $entry, array $data, ?string $clientId): array
    {
        $parent = self::lock($entry);
        if ($clientId !== null && ($existing = self::made($parent, $clientId)) !== null) {
            return [$existing, true];
        }
        $kind = JournalFollowupKind::from((string) ($data['kind'] ?? 'log'));
        $date = (string) $data['date'];
        $fields = self::fields($data);
        self::says($parent, $kind, $fields);
        if ($kind === JournalFollowupKind::Closed && $parent->resolved) {
            Input::fail('kind', 'already_closed');
        }
        if ($kind === JournalFollowupKind::Reopened && ! $parent->resolved) {
            Input::fail('kind', 'not_closed');
        }
        self::dated($ctx, $parent, $kind, $date, null);

        if ($kind === JournalFollowupKind::Reopened) {
            // a record closed without a row (an edit of the entry itself) gets the closing it
            // never had, so the thread shows that it was over before it came back
            $closedOn = self::closedOn($ctx, $parent);
            if ($closedOn !== null && self::events($parent)->first()?->kind !== JournalFollowupKind::Closed) {
                self::add($parent, JournalFollowupKind::Closed, $closedOn, [], null);
            }
        }
        $row = self::add($parent, $kind, $date, $fields, $clientId);
        if ($kind->isEvent()) {
            $parent->resolved = $kind === JournalFollowupKind::Closed;
            $parent->resolved_on = $kind === JournalFollowupKind::Closed ? $date : null;
            $parent->ask_after = null;
            RowVersion::save($parent);
        }

        return [$row, false];
    }

    /**
     * What a row of this kind may say under this entry: rows exist only under an injury or an
     * illness, symptoms only under an illness, a closing carries only a note, and a log says at
     * least one thing.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function says(JournalEntry $parent, JournalFollowupKind $kind, array $fields): void
    {
        if (! $parent->isTracked()) {
            Input::fail('entry', 'no_thread');
        }
        if ($kind === JournalFollowupKind::Closed) {
            foreach (['rating', 'training', 'symptoms'] as $field) {
                if (($fields[$field] ?? null) !== null) {
                    Input::fail($field, 'prohibited');
                }
            }
        }
        if (($fields['symptoms'] ?? null) !== null && $parent->type !== JournalEntryType::Illness) {
            Input::fail('symptoms', 'illness_only');
        }
        if ($kind === JournalFollowupKind::Log && ! self::holds($fields)) {
            Input::fail('followup', 'empty');
        }
    }

    /**
     * Where a row may stand in time: never ahead of today or before the entry; a log on a closed
     * record only up to the day it was resolved; a reopening not before that day; a closing not
     * before what is already written; a closing or a reopening never out of order with the
     * record's other events ($row is the one being moved, null for a new one).
     */
    private static function dated(Context $ctx, JournalEntry $parent, JournalFollowupKind $kind, string $date, ?JournalFollowup $row): void
    {
        if ($date > $ctx->today) {
            Input::fail('date', 'future_date');
        }
        if ($date < self::day($parent)) {
            Input::fail('date', 'before_start');
        }
        $closedOn = self::closedOn($ctx, $parent);
        if ($kind === JournalFollowupKind::Log) {
            if ($closedOn !== null && $date > $closedOn) {
                Input::fail('date', 'after_closed');
            }

            return;
        }
        if ($row === null && $kind === JournalFollowupKind::Reopened && $closedOn !== null && $date < $closedOn) {
            Input::fail('date', 'before_closed');
        }
        // newest first: the event before this one in time is the next in the list
        $events = self::events($parent)->values();
        $at = $row === null ? -1 : $events->search(fn (JournalFollowup $e) => $e->is($row));
        if ($kind === JournalFollowupKind::Closed) {
            // The closing the record's state stands on (a new one, or the newest event of a
            // closed record) comes after everything written; an older one stays after what
            // stands on or before it now.
            $standing = $row === null || ($at === 0 && $parent->resolved);
            $written = $parent->followups()->whereIn('kind', [JournalFollowupKind::Log->value, JournalFollowupKind::Reopened->value])
                ->when(! $standing, fn ($q) => $q->where('local_date', '<=', self::day($row)))
                ->max('local_date');
            if ($written !== null && $date < substr((string) $written, 0, 10)) {
                Input::fail('date', 'before_logs');
            }
        }
        $before = $events->get($at + 1);
        $after = $at > 0 ? $events->get($at - 1) : null;
        if (($before !== null && $date < self::day($before)) || ($after !== null && $date > self::day($after))) {
            Input::fail('date', 'out_of_order');
        }
    }

    /**
     * The day a closed record was over, null for an open one or one closed without a date. A
     * date ahead of today (an entry can hold one) counts as today: nothing is over in the future.
     */
    private static function closedOn(Context $ctx, JournalEntry $parent): ?string
    {
        $on = $parent->resolved ? $parent->resolved_on?->format('Y-m-d') : null;

        return $on === null ? null : max(self::day($parent), min($on, $ctx->today));
    }

    /**
     * The fields a body names, as they are stored: text trimmed ('' is null), symptoms in the
     * enum's order (none is null). A key the body does not name is absent.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function fields(array $data): array
    {
        $out = [];
        if (array_key_exists('rating', $data)) {
            $out['rating'] = $data['rating'] === null ? null : (int) $data['rating'];
        }
        if (array_key_exists('training', $data)) {
            $out['training'] = $data['training'] === null ? null : JournalTraining::from((string) $data['training']);
        }
        if (array_key_exists('symptoms', $data)) {
            $picked = array_values(array_intersect(JournalSymptom::values(), (array) ($data['symptoms'] ?? [])));
            $out['symptoms'] = $picked === [] ? null : $picked;
        }
        if (array_key_exists('note', $data)) {
            $note = $data['note'] === null ? null : trim((string) $data['note']);
            $out['note'] = $note === '' ? null : $note;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function stored(JournalFollowup $row): array
    {
        return ['rating' => $row->rating, 'training' => $row->training, 'symptoms' => $row->symptoms, 'note' => $row->note];
    }

    /** @param array<string, mixed> $fields */
    private static function holds(array $fields): bool
    {
        return array_filter($fields, fn ($v) => $v !== null) !== [];
    }

    /** @param array<string, mixed> $fields */
    private static function add(JournalEntry $parent, JournalFollowupKind $kind, string $date, array $fields, ?string $clientId): JournalFollowup
    {
        $row = $parent->followups()->make();
        $row->kind = $kind;
        $row->client_id = $clientId;
        self::fill($row, ['date' => $date] + $fields);
        RowVersion::save($row);

        return $row;
    }

    /** @param array<string, mixed> $fields */
    private static function fill(JournalFollowup $row, array $fields): void
    {
        $row->local_date = $fields['date'];
        foreach (['rating', 'training', 'symptoms', 'note'] as $field) {
            if (array_key_exists($field, $fields)) {
                $row->setAttribute($field, $fields[$field]);
            }
        }
    }

    private static function lock(JournalEntry $entry): JournalEntry
    {
        /** @var JournalEntry */
        return JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * The row a client_id already made. A key is the user's, not the entry's: one that made a row
     * under another entry cannot make a second here.
     */
    private static function made(JournalEntry $entry, string $clientId): ?JournalFollowup
    {
        $row = JournalFollowup::query()->where('client_id', $clientId)->first();
        if ($row !== null && (int) $row->journal_entry_id !== (int) $entry->getKey()) {
            Input::fail('client_id', 'taken');
        }

        return $row;
    }

    /**
     * The record's closings and reopenings, newest first.
     *
     * @return Collection<int, JournalFollowup>
     */
    private static function events(JournalEntry $parent): Collection
    {
        return $parent->followups()->whereIn('kind', [JournalFollowupKind::Closed->value, JournalFollowupKind::Reopened->value])
            ->orderByDesc('local_date')->orderByDesc('id')->get();
    }

    private static function day(JournalEntry|JournalFollowup $row): string
    {
        return $row->local_date->format('Y-m-d');
    }

    private static function result(int $status, Context $ctx, JournalFollowup $row, ?bool $replayed, ?JournalEntry $parent = null): WriteResult
    {
        $parent ??= JournalEntry::query()->whereKey($row->journal_entry_id)->firstOrFail();
        $thread = Thread::of($parent);
        $body = ['followup' => self::view($row, $thread->opening(self::day($parent))), 'entry' => Journal::view($parent, $ctx->today, $thread)];

        return new WriteResult($status, $replayed === null ? $body : $body + ['replayed' => $replayed]);
    }
}
