<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\JournalEntryType;
use App\Models\Enums\JournalSide;
use App\Models\JournalEntry;
use App\Support\RowVersion;
use Illuminate\Support\Facades\DB;

/**
 * The journal's event log: an injury, an illness, a note or a
 * weight on a date, with an area, a side, a label, a severity 1-5, a note, a value (kg for a
 * weight), resolved / resolved_on and whether it affects running. Its own store, never merged
 * with the check-ins or the ratings. Listed with filters (type, dates, open injuries, words),
 * created idempotently by client_id, edited field by field (version, 409 when stale), deleted.
 *
 * An injury or an illness is one record that stays open until it is resolved; what is written
 * about its days lives in the rows under it (Followups), and an entry is shown with what those
 * rows add up to (Thread): how many, the newest rating, which day of the record it is.
 *
 * `imported: true` marks an entry that came from an imported journal file (provenance only).
 */
final class Journal
{
    public const LIST_DAYS = 180;

    private const RULES = [
        'type' => ['sometimes', 'required', 'string', 'in:injury,illness,note,weight'],
        'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        'area' => ['sometimes', 'nullable', 'string', 'max:64'],
        'side' => ['sometimes', 'nullable', 'string', 'in:left,right,both'],
        'label' => ['sometimes', 'nullable', 'string', 'max:255'],
        'severity' => ['sometimes', 'nullable', 'integer', 'between:1,5'],
        'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        'value' => ['sometimes', 'nullable', 'numeric', 'between:0,1000'],
        'resolved' => ['sometimes', 'boolean'],
        'resolved_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        'affects_running' => ['sometimes', 'nullable', 'boolean'],
        'version' => ['nullable', 'integer', 'min:1'],
    ];

    /** Only an edit sets the day before which "is it over?" is not asked. */
    private const EDIT_RULES = [
        'ask_after' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
    ];

    /**
     * GET /api/v1/wellness/journal?type=&from=&to=&open=1&q=
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function list(Context $ctx, array $query): array
    {
        $unreadable = [];
        $active = [];
        $types = null;
        if (isset($query['type']) && $query['type'] !== '' && $query['type'] !== 'all') {
            $want = array_values(array_filter(array_map('trim', explode(',', (string) (is_scalar($query['type']) ? $query['type'] : '')))));
            $types = array_values(array_intersect($want, JournalEntryType::values()));
            if ($types === [] || count($types) !== count($want)) {
                $unreadable[] = 'type';
            }
            if ($types === []) {
                $types = null;
            } else {
                $active[] = ['key' => 'type', 'value' => implode(',', $types)];
            }
        }
        $to = self::date($query, 'to', $unreadable) ?? $ctx->today;
        $from = self::date($query, 'from', $unreadable) ?? Dates::shift($to, -(self::LIST_DAYS - 1));
        if ($from > $to) {
            $unreadable[] = 'from';
            $from = Dates::shift($to, -(self::LIST_DAYS - 1));
        }
        $open = in_array((string) ($query['open'] ?? ''), ['1', 'true', 'yes', 'on'], true);
        if ($open) {
            $active[] = ['key' => 'open', 'value' => '1'];
        }
        $q = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if ($q !== '') {
            $active[] = ['key' => 'q', 'value' => $q];
        }

        $rows = JournalEntry::query()
            ->whereBetween('local_date', [$from, $to])
            ->when($types !== null, fn ($w) => $w->whereIn('type', $types))
            ->when($open, fn ($w) => $w->whereIn('type', ['injury', 'illness'])->where('resolved', false))
            ->orderByDesc('local_date')->orderByDesc('id')->get();
        if ($q !== '') {
            $needle = self::fold($q);
            $rows = $rows->filter(fn (JournalEntry $e) => str_contains(self::fold(implode(' ', [$e->area, $e->label, $e->note])), $needle))->values();
        }
        // unresolved injuries and illnesses from before the window, so a niggle never falls off the screen
        $openBefore = JournalEntry::query()->where('local_date', '<', $from)->whereIn('type', ['injury', 'illness'])
            ->where('resolved', false)->orderByDesc('local_date')->get();
        $byType = array_fill_keys(JournalEntryType::values(), 0);
        foreach ($rows as $e) {
            $byType[$e->type?->value ?? 'note']++;
        }

        $threads = Thread::load($rows->concat($openBefore)->modelKeys());

        return [
            'from' => $from,
            'to' => $to,
            'today' => $ctx->today,
            'count' => $rows->count(),
            'counts' => ['by_type' => $byType],
            'entries' => self::views($rows, $ctx->today, $threads),
            'open_before' => self::views($openBefore, $ctx->today, $threads),
            'types' => JournalEntryType::values(),
            'filters' => ['active' => $active, 'unreadable' => $unreadable],
        ];
    }

    /**
     * GET /api/v1/wellness/journal/closed: every closed injury and illness, the newest closing
     * first and those closed without a date last.
     *
     * @return array<string, mixed>
     */
    public static function closed(Context $ctx): array
    {
        $rows = JournalEntry::query()->whereIn('type', ['injury', 'illness'])->where('resolved', true)
            ->orderByRaw('resolved_on desc nulls last')->orderByDesc('local_date')->orderByDesc('id')->get();

        return ['today' => $ctx->today, 'entries' => self::views($rows, $ctx->today, Thread::load($rows->modelKeys()))];
    }

    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, array $body): WriteResult
    {
        Input::refuseBooleans(is_array($body['first'] ?? null) ? $body['first'] : [], ['rating'], 'first.');
        $first = ['first' => ['sometimes', 'nullable', 'array']];
        foreach (Followups::FIELD_RULES as $field => $rules) {
            $first["first.{$field}"] = $rules;
        }
        $data = Input::validate(Input::decimals($body, ['value']), ['client_id' => ClientId::RULE,
            'type' => ['required', 'string', 'in:injury,illness,note,weight']] + self::RULES + $first);
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null && ($existing = JournalEntry::query()->where('client_id', $clientId)->first()) !== null) {
            return new WriteResult(200, ['entry' => self::view($existing, $ctx->today), 'replayed' => true]);
        }
        $data['date'] ??= $ctx->today;
        self::rules($ctx, $data, null);

        [$row, $replayed] = ClientId::once($clientId, function () use ($data, $clientId): JournalEntry {
            $e = new JournalEntry;
            $e->client_id = $clientId;
            self::fill($e, $data);
            RowVersion::save($e);
            Followups::open($e, (array) ($data['first'] ?? []), $clientId);

            return $e;
        }, fn (string $id) => JournalEntry::query()->where('client_id', $id)->first());

        return new WriteResult($replayed ? 200 : 201, ['entry' => self::view($row, $ctx->today), 'replayed' => $replayed]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, JournalEntry $entry, array $body): WriteResult
    {
        $data = Input::validate(Input::decimals($body, ['value']), self::RULES + self::EDIT_RULES);

        return DB::transaction(function () use ($ctx, $entry, $body, $data): WriteResult {
            /** @var JournalEntry $row */
            $row = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $thread = Thread::of($row);
            RowVersion::check($row, $body, fn () => self::view($row, $ctx->today, $thread));
            self::rules($ctx, $data, $row, $thread);
            self::fill($row, $data);
            RowVersion::save($row);

            return new WriteResult(200, ['entry' => self::view($row, $ctx->today, $thread), 'replayed' => false]);
        });
    }

    /** Deleting an entry takes its rows with it. */
    public static function delete(JournalEntry $entry): WriteResult
    {
        $id = (int) $entry->getKey();
        $entry->delete();

        return new WriteResult(200, ['deleted' => $id]);
    }

    /**
     * An entry as the API shows it, with what its rows add up to. Without a thread handed in it
     * is read here: a list reads them all at once (views).
     *
     * @return array<string, mixed>
     */
    public static function view(JournalEntry $e, string $today, ?Thread $thread = null): array
    {
        $thread ??= Thread::of($e);
        $date = $e->local_date->format('Y-m-d');
        $resolvedOn = $e->resolved_on?->format('Y-m-d');

        return [
            'id' => (int) $e->getKey(),
            'client_id' => $e->client_id,
            'version' => (int) ($e->version ?? 1),
            'date' => $date,
            'type' => $e->type?->value ?? 'note',
            'area' => $e->area,
            'label' => $e->label,
            'severity' => $e->severity,
            'note' => $e->note,
            'value' => $e->value,
            'resolved' => (bool) $e->resolved,
            'resolved_on' => $resolvedOn,
            'affects_running' => $e->affects_running,
            'imported' => $e->import_key !== null,
            'updated_at' => $e->updated_at?->toIso8601String(),
            'side' => $e->side?->value,
            'ask_after' => $e->ask_after?->format('Y-m-d'),
            'followups' => $thread->rows(),
            'last' => $thread->last(),
            'day' => $thread->day($e, $today),
        ];
    }

    /**
     * @param  iterable<JournalEntry>  $entries
     * @param  array<int, Thread>  $threads  Thread::load() of (at least) these entries
     * @return list<array<string, mixed>>
     */
    public static function views(iterable $entries, string $today, array $threads): array
    {
        $out = [];
        foreach ($entries as $e) {
            $out[] = self::view($e, $today, $threads[(int) $e->getKey()] ?? null);
        }

        return $out;
    }

    /**
     * The checks that need the row: no date ahead of today, a weight needs its value, a
     * resolution date not before the entry, no question postponed into the past; and, for an
     * entry that has rows, a type that stays and a date not after the first of them. A new
     * resolution date is never ahead of today or before the day the record last came back; one
     * the entry holds already is not judged again, so the entry can still be edited.
     *
     * @param  array<string, mixed>  $data
     */
    private static function rules(Context $ctx, array $data, ?JournalEntry $row, ?Thread $thread = null): void
    {
        $date = (string) ($data['date'] ?? $row?->local_date->format('Y-m-d'));
        if ($date > $ctx->today) {
            Input::fail('date', 'future_date');
        }
        $type = (string) ($data['type'] ?? $row?->type?->value ?? 'note');
        $value = array_key_exists('value', $data) ? $data['value'] : $row?->value;
        if ($type === 'weight' && $value === null) {
            Input::fail('value', 'required');
        }
        $resolvedOn = array_key_exists('resolved_on', $data) ? $data['resolved_on'] : $row?->resolved_on?->format('Y-m-d');
        if ($resolvedOn !== null && $resolvedOn < $date) {
            Input::fail('resolved_on', 'before_start');
        }
        if ($resolvedOn !== null && array_key_exists('resolved_on', $data) && $resolvedOn !== $row?->resolved_on?->format('Y-m-d')) {
            if ($resolvedOn > $ctx->today) {
                Input::fail('resolved_on', 'future_date');
            }
            $back = $thread?->reopenedOn();
            if ($back !== null && $resolvedOn < $back) {
                Input::fail('resolved_on', 'before_reopened');
            }
        }
        if (($data['ask_after'] ?? null) !== null && $data['ask_after'] < $ctx->today) {
            Input::fail('ask_after', 'past_date');
        }
        if ($row !== null && $thread !== null && $thread->rows() > 0) {
            if ($type !== ($row->type?->value ?? 'note')) {
                Input::fail('type', 'has_followups');
            }
            if ($date > $thread->oldest()) {
                Input::fail('date', 'after_followups');
            }
        }
    }

    /** @param array<string, mixed> $data */
    private static function fill(JournalEntry $e, array $data): void
    {
        if (array_key_exists('type', $data)) {
            $e->type = JournalEntryType::from((string) $data['type']);
        }
        if (array_key_exists('date', $data)) {
            $e->local_date = $data['date'];
        }
        foreach (['area', 'label', 'note'] as $text) {
            if (array_key_exists($text, $data)) {
                $value = $data[$text] === null ? null : trim((string) $data[$text]);
                $e->setAttribute($text, $value === '' ? null : $value);
            }
        }
        if (array_key_exists('side', $data)) {
            $e->side = $data['side'] === null ? null : JournalSide::from((string) $data['side']);
        }
        if (array_key_exists('ask_after', $data)) {
            $e->ask_after = $data['ask_after'];
        }
        if (array_key_exists('severity', $data)) {
            $e->severity = $data['severity'] === null ? null : (int) $data['severity'];
        }
        if (array_key_exists('value', $data)) {
            $e->value = $data['value'] === null ? null : round((float) $data['value'], 2);
        }
        if (array_key_exists('resolved', $data)) {
            $e->resolved = (bool) $data['resolved'];
            if (! $e->resolved) {
                $e->resolved_on = null;
            }
        }
        if (array_key_exists('resolved_on', $data)) {
            $e->resolved_on = $data['resolved_on'];
            if ($data['resolved_on'] !== null) {
                $e->resolved = true;
            }
        }
        if (array_key_exists('affects_running', $data)) {
            $e->affects_running = $data['affects_running'] === null ? null : (bool) $data['affects_running'];
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<string>  $unreadable
     */
    private static function date(array $query, string $key, array &$unreadable): ?string
    {
        $v = $query[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v) && Dates::valid($v)) {
            return $v;
        }
        $unreadable[] = $key;

        return null;
    }

    /** Lower case with the Serbian diacritics folded (đ = dj), for the words filter. */
    private static function fold(string $text): string
    {
        $text = mb_strtolower($text);

        return strtr($text, ['đ' => 'dj', 'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z']);
    }
}
