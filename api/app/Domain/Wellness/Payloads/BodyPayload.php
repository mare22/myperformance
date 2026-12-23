<?php

declare(strict_types=1);

namespace App\Domain\Wellness\Payloads;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Wellness\Fields;
use App\Domain\Wellness\Followups;
use App\Domain\Wellness\Journal;
use App\Domain\Wellness\Thread;
use App\Models\Enums\JournalEntryType;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\WellnessCheckin;
use Illuminate\Database\Eloquent\Model;

/**
 * The Body page: what is still going on and the diary.
 *
 * - `open`: every open injury and illness whatever its age, the one written about most recently
 *   first, each with the worst rating of its last days (null = nothing rated that day, never 0),
 *   how long it has been quiet and whether to ask if it is over.
 * - `days`: the window's days that hold anything, newest first: the morning check-in of that day
 *   and what was written for it, in the order it was written. A row of a thread stands on its own
 *   date; an injury or an illness stands on its date only when no row opens it there; a note is an
 *   entry by itself; a weight is never listed (it belongs to the check-in).
 * - `closed.count` for the link to the closed records, `older` when anything lies before the window.
 *
 * A fixed number of queries whatever the window holds: the threads are read once for every entry
 * on the page.
 */
final class BodyPayload
{
    /** Days the diary covers by default (two weeks) and at most. */
    public const DAYS = 14;

    public const MAX_DAYS = 400;

    /** An open record's bars cover at most this many days, ending today. */
    public const SERIES_DAYS = 14;

    /**
     * GET /api/v1/wellness/body?from=&to=
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $today = $ctx->today;
        $to = min(self::date($query, 'to') ?? $today, $today);
        $from = self::date($query, 'from') ?? Dates::shift($to, -(self::DAYS - 1));
        if ($from > $to) {
            $from = Dates::shift($to, -(self::DAYS - 1));
        }
        $from = max($from, Dates::shift($to, -(self::MAX_DAYS - 1)));

        $tracked = [JournalEntryType::Injury->value, JournalEntryType::Illness->value];
        $open = JournalEntry::query()->whereIn('type', $tracked)->where('resolved', false)->get();
        $listed = JournalEntry::query()->whereBetween('local_date', [$from, $to])
            ->where('type', '<>', JournalEntryType::Weight->value)->get();
        $rows = JournalFollowup::query()->whereBetween('local_date', [$from, $to])->get();
        $entries = $open->concat($listed)->keyBy(fn (JournalEntry $e) => (int) $e->getKey());
        $missing = $rows->pluck('journal_entry_id')->unique()->diff($entries->keys());
        if ($missing->isNotEmpty()) {
            // rows of a record that began before the window and is closed by now
            foreach (JournalEntry::query()->whereKey($missing->all())->get() as $e) {
                $entries->put((int) $e->getKey(), $e);
            }
        }
        $threads = Thread::load($entries->keys());
        $checkins = WellnessCheckin::query()->whereBetween('local_date', [$from, $to])->get();

        $cards = [];
        foreach ($open as $e) {
            $thread = $threads[(int) $e->getKey()];
            $start = $e->local_date->format('Y-m-d');
            $cards[] = [
                'entry' => Journal::view($e, $today, $thread),
                'series' => $thread->series(max($start, Dates::shift($today, -(self::SERIES_DAYS - 1))), $today),
                'ask' => $thread->ask($e, $today, $ctx->timezone),
                'quiet_days' => $thread->quietDays($e, $today, $ctx->timezone),
                'active' => max($thread->newest() ?? $start, $start),
            ];
        }
        usort($cards, fn (array $a, array $b) => [$b['active'], $b['entry']['id']] <=> [$a['active'], $a['entry']['id']]);

        // the day's items with when each was written, to list them in that order
        $items = [];
        foreach ($rows as $f) {
            $e = $entries->get($f->journal_entry_id);
            $opening = $threads[(int) $e->getKey()]->opening($e->local_date->format('Y-m-d'));
            $items[$f->local_date->format('Y-m-d')][] = [self::written($f), 1, (int) $f->getKey(),
                ['kind' => 'followup', 'followup' => Followups::view($f, $opening), 'entry' => Followups::ref($e)]];
        }
        foreach ($listed as $e) {
            $date = $e->local_date->format('Y-m-d');
            $thread = $threads[(int) $e->getKey()];
            if ($e->isTracked() && $thread->opening($date) !== null) {
                continue;
            }
            $items[$date][] = [self::written($e), 0, (int) $e->getKey(), ['kind' => 'entry', 'entry' => Journal::view($e, $today, $thread)]];
        }
        $records = [];
        foreach ($checkins as $c) {
            $records[$c->local_date->format('Y-m-d')] = Fields::view($c);
        }
        $dates = array_unique([...array_keys($items), ...array_keys($records)]);
        rsort($dates);
        $days = [];
        foreach ($dates as $date) {
            $list = $items[$date] ?? [];
            usort($list, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
            $days[] = ['date' => $date, 'checkin' => $records[$date] ?? null, 'items' => array_column($list, 3)];
        }

        $choices = JournalEntryPayload::choices();

        return [
            'today' => $today,
            'from' => $from,
            'to' => $to,
            'open' => array_map(fn (array $c) => array_diff_key($c, ['active' => true]), $cards),
            'days' => $days,
            'closed' => ['count' => JournalEntry::query()->whereIn('type', $tracked)->where('resolved', true)->count()],
            // a row never stands before its entry, so the entries speak for the rows too
            'older' => WellnessCheckin::query()->where('local_date', '<', $from)->exists()
                || JournalEntry::query()->where('local_date', '<', $from)->where('type', '<>', JournalEntryType::Weight->value)->exists(),
            'scale' => $choices['scale'],
            'ask' => ['silent_days' => Thread::SILENT_DAYS, 'painfree_days' => Thread::PAINFREE_DAYS, 'snooze_days' => Thread::SNOOZE_DAYS],
        ] + $choices;
    }

    /** When a row was written, as a sortable string (rows written in the same second keep their ids' order). */
    private static function written(Model $row): string
    {
        return (string) $row->getAttribute('created_at')?->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $query */
    private static function date(array $query, string $key): ?string
    {
        $v = $query[$key] ?? null;

        return is_string($v) && Dates::valid($v) ? $v : null;
    }
}
