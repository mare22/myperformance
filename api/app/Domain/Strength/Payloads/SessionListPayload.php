<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\SetMath;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\Enums\ParseStatus;
use App\Models\StrengthSession;

/**
 * The coach's list of the user's gym sessions (the strength tool), newest first, a page at a time
 * (`limit` 1-100, default 20, `offset`), optionally one `status` (pending|parsed|needs_input) or
 * one day (`date`). A row says what the session came to; a pending sentence has no counts
 * (null: not known yet, never 0). A manual session left without a set is not listed
 * (StrengthSession::recorded).
 */
final class SessionListPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20) ?: 20));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $unreadable = [];
        $base = StrengthSession::query()->recorded();
        $status = $query['status'] ?? null;
        if (is_string($status) && $status !== '') {
            if (in_array($status, ParseStatus::values(), true)) {
                $base->where('status', $status);
            } else {
                $unreadable[] = 'status';
            }
        }
        $date = $query['date'] ?? null;
        if (is_string($date) && $date !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                $base->where('local_date', $date);
            } else {
                $unreadable[] = 'date';
            }
        }
        $total = (clone $base)->count();
        $page = (clone $base)->orderByDesc('local_date')->orderByRaw('time desc nulls last')->orderByDesc('id')
            ->offset($offset)->limit($limit)->get();
        $index = ExerciseIndex::load($ctx->today);
        $lines = SessionPayload::lines($page->modelKeys(), $index);
        $activities = Activity::query()->whereIn('id', $page->pluck('activity_id')->filter()->all())->get()->keyBy('id');

        $rows = [];
        foreach ($page as $s) {
            $mine = $lines[$s->getKey()] ?? [];
            $known = $mine !== [];
            $totals = SetMath::totals(array_map(fn ($l) => ['metric' => $l['metric'], 'sets' => $l['sets']], $mine));
            $names = [];
            $movements = [];
            foreach ($mine as $l) {
                $key = $l['ref'] ?? 'line:'.$l['id'];
                $names[$key] = $l['name'];
                $movements[$key] = ['name' => $l['name'], 'name_sr' => $l['name_sr']];
            }
            $a = $s->activity_id !== null ? $activities->get($s->activity_id) : null;
            $rows[] = SessionPayload::header($s) + [
                'activity' => $a === null ? null : SessionPayload::activityRow($a),
                'exercises' => $known ? count($names) : null,
                'sets' => $known ? $totals['sets'] : null,
                'working_sets' => $known ? $totals['working_sets'] : null,
                'tonnage_kg' => $known ? $totals['tonnage_kg'] : null,
                'tonnage_partial' => $known ? $totals['tonnage_partial'] : null,
                'names' => array_values(array_slice($names, 0, 6)),
                // the same movements with the Serbian gloss for display (identity stays the English name)
                'movements' => array_values(array_slice($movements, 0, 6)),
            ];
        }
        $counts = StrengthSession::query()->recorded()->groupBy('status')->selectRaw('status, count(*) as n')->toBase()->pluck('n', 'status');

        return [
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $offset + count($rows) < $total,
            'unreadable' => $unreadable,
            'counts' => [
                'pending' => (int) ($counts['pending'] ?? 0),
                'needs_input' => (int) ($counts['needs_input'] ?? 0),
                'parsed' => (int) ($counts['parsed'] ?? 0),
            ],
            'sessions' => $rows,
        ];
    }
}
