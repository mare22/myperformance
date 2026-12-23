<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\LifeEventKind;
use App\Models\LifeEvent;
use App\Support\RowVersion;
use Illuminate\Support\Facades\DB;

/**
 * The season's life events: a date or a range, a title, a kind
 * (travel | event | work | other) and a note. Created (idempotent by client_id), edited
 * field by field (version, 409 when stale) and deleted. They never enter a count: the plan is
 * guidance the athlete adjusts by feel, and these are what it is adjusted around.
 */
final class LifeEvents
{
    public const KINDS = ['travel', 'event', 'work', 'other'];

    private const RULES = [
        'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        'title' => ['sometimes', 'required', 'string', 'max:120'],
        'kind' => ['sometimes', 'required', 'string', 'in:travel,event,work,other'],
        'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        'version' => ['nullable', 'integer', 'min:1'],
    ];

    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, array $body): WriteResult
    {
        $data = Input::validate($body, ['client_id' => ClientId::RULE,
            'date' => ['required', 'date_format:Y-m-d'], 'title' => ['required', 'string', 'max:120']] + self::RULES);
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null && ($existing = LifeEvent::query()->where('client_id', $clientId)->first()) !== null) {
            return new WriteResult(200, ['event' => self::view($existing), 'replayed' => true]);
        }
        self::checkRange((string) $data['date'], $data['end_date'] ?? null);

        [$row, $replayed] = ClientId::once($clientId, function () use ($data, $clientId): LifeEvent {
            $e = new LifeEvent;
            $e->client_id = $clientId;
            self::fill($e, $data);
            RowVersion::save($e);

            return $e;
        }, fn (string $id) => LifeEvent::query()->where('client_id', $id)->first());

        return new WriteResult($replayed ? 200 : 201, ['event' => self::view($row), 'replayed' => $replayed]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, LifeEvent $event, array $body): WriteResult
    {
        $data = Input::validate($body, self::RULES);

        return DB::transaction(function () use ($event, $body, $data): WriteResult {
            /** @var LifeEvent $row */
            $row = LifeEvent::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            RowVersion::check($row, $body, fn () => self::view($row));
            $start = (string) ($data['date'] ?? $row->local_date->format('Y-m-d'));
            $end = array_key_exists('end_date', $data) ? $data['end_date'] : $row->end_date?->format('Y-m-d');
            self::checkRange($start, $end);
            self::fill($row, $data);
            RowVersion::save($row);

            return new WriteResult(200, ['event' => self::view($row), 'replayed' => false]);
        });
    }

    public static function delete(LifeEvent $event): WriteResult
    {
        $id = (int) $event->getKey();
        $event->delete();

        return new WriteResult(200, ['deleted' => $id]);
    }

    /** @return array<string, mixed> */
    public static function view(LifeEvent $e): array
    {
        $start = $e->local_date->format('Y-m-d');

        return [
            'id' => (int) $e->getKey(),
            'client_id' => $e->client_id,
            'version' => (int) ($e->version ?? 1),
            'date' => $start,
            'end_date' => $e->end_date?->format('Y-m-d'),
            'days' => Dates::span($start, $e->lastDay()),
            'title' => $e->title,
            'kind' => $e->kind?->value ?? 'event',
            'note' => $e->note,
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function fill(LifeEvent $e, array $data): void
    {
        if (array_key_exists('date', $data)) {
            $e->local_date = $data['date'];
        }
        if (array_key_exists('end_date', $data)) {
            // a one-day event keeps no range
            $e->end_date = $data['end_date'] === null || $data['end_date'] === ($data['date'] ?? $e->local_date?->format('Y-m-d'))
                ? null : $data['end_date'];
        }
        if (array_key_exists('title', $data)) {
            $e->title = trim((string) $data['title']);
        }
        if (array_key_exists('kind', $data)) {
            $e->kind = LifeEventKind::from((string) $data['kind']);
        }
        if (array_key_exists('note', $data)) {
            $note = $data['note'] === null ? null : trim((string) $data['note']);
            $e->note = $note === '' ? null : $note;
        }
    }

    private static function checkRange(string $start, ?string $end): void
    {
        if ($end !== null && $end < $start) {
            Input::fail('end_date', 'before_start');
        }
        if ($end !== null && Dates::span($start, $end) > 366) {
            Input::fail('end_date', 'too_long');
        }
    }
}
