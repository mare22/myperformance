<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\JournalFollowupKind;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use Carbon\CarbonImmutable;

/**
 * What the rows under one journal entry add up to, day by day: how many there are, the worst
 * rating of each day, the newest rating, which row opened the record, how long it has been
 * quiet and whether it is time to ask if it is over. Read for any number of entries with one
 * grouped query (load), so a list never asks per entry.
 *
 * Missing is not zero: a day without a rated row has no rating here (null in a series), and only
 * days that have one take part in "the two newest rated days".
 *
 * A record that was closed and came back has stretches: `day` counts the one it is in, and the
 * time it stood closed is not a row of days nobody wrote about. Nothing here runs past today,
 * whatever date an entry holds.
 */
final class Thread
{
    /** Without a row for this many days an open record asks whether it is over. */
    public const SILENT_DAYS = 7;

    /** This many newest rated days, all at 0, make it ask as well. */
    public const PAINFREE_DAYS = 2;

    /** How long "ask me later" silences the question (the screen writes ask_after = today + this). */
    public const SNOOZE_DAYS = 7;

    /**
     * @param  list<array{date: string, rows: int, logs: int, worst: ?int, last: ?int, first_id: int, first_kind: string, reopened: bool, last_event: ?string, written: ?string}>  $days  oldest first, only days that have a row
     */
    private function __construct(private readonly array $days) {}

    /**
     * The threads of the given entries; an entry without rows gets an empty one.
     *
     * @param  iterable<int|string>  $entryIds
     * @return array<int, self>
     */
    public static function load(iterable $entryIds): array
    {
        $ids = [];
        foreach ($entryIds as $id) {
            $ids[(int) $id] = true;
        }
        if ($ids === []) {
            return [];
        }
        $days = array_fill_keys(array_keys($ids), []);
        $rows = JournalFollowup::query()->whereIn('journal_entry_id', array_keys($ids))
            ->groupBy('journal_entry_id', 'local_date')
            ->orderBy('journal_entry_id')->orderBy('local_date')
            ->selectRaw('journal_entry_id, local_date, count(*) as n, max(rating) as worst, min(id) as first_id')
            // a reopening that says something (a rating, the training, symptoms, a note) is a row about its day too
            ->selectRaw("count(*) filter (where kind = 'log' or (kind = 'reopened' and (rating is not null or training is not null or coalesce(note, '') <> '' or jsonb_array_length(coalesce(symptoms, '[]'::jsonb)) > 0))) as logs")
            ->selectRaw("bool_or(kind = 'reopened') as reopened")
            // the newest rated row of the day, and the kind of its first row
            ->selectRaw('(array_agg(rating order by id desc) filter (where rating is not null))[1] as last')
            ->selectRaw('(array_agg(kind order by id))[1] as first_kind')
            // the day's last closing or reopening, and when its newest row was written
            ->selectRaw("(array_agg(kind order by id desc) filter (where kind <> 'log'))[1] as last_event")
            ->selectRaw('(array_agg(created_at order by id desc))[1] as written')
            ->toBase()->get();
        foreach ($rows as $row) {
            $days[(int) $row->journal_entry_id][] = [
                'date' => substr((string) $row->local_date, 0, 10),
                'rows' => (int) $row->n,
                'logs' => (int) $row->logs,
                'worst' => $row->worst === null ? null : (int) $row->worst,
                'last' => $row->last === null ? null : (int) $row->last,
                'first_id' => (int) $row->first_id,
                'first_kind' => (string) $row->first_kind,
                'reopened' => (bool) $row->reopened,
                'last_event' => $row->last_event === null ? null : (string) $row->last_event,
                'written' => $row->written === null ? null : (string) $row->written,
            ];
        }

        return array_map(fn (array $d) => new self($d), $days);
    }

    public static function of(JournalEntry $entry): self
    {
        return self::load([$entry->getKey()])[(int) $entry->getKey()];
    }

    /** Rows of any kind. */
    public function rows(): int
    {
        return array_sum(array_column($this->days, 'rows'));
    }

    /**
     * Rows the athlete wrote about a day: every `log`, and a reopening that also says how the day
     * was. Not a closing, and not a reopening that only reopens.
     */
    public function logs(): int
    {
        return array_sum(array_column($this->days, 'logs'));
    }

    /** The day of the newest row of any kind. */
    public function newest(): ?string
    {
        return $this->days === [] ? null : $this->days[count($this->days) - 1]['date'];
    }

    /** The day of the oldest row of any kind. */
    public function oldest(): ?string
    {
        return $this->days[0]['date'] ?? null;
    }

    /** The day it last came back: the date of the newest reopening, or null when it never did. */
    public function reopenedOn(): ?string
    {
        for ($i = count($this->days) - 1; $i >= 0; $i--) {
            if ($this->days[$i]['reopened']) {
                return $this->days[$i]['date'];
            }
        }

        return null;
    }

    /**
     * The newest row that has a rating.
     *
     * @return array{date: string, rating: int}|null
     */
    public function last(): ?array
    {
        for ($i = count($this->days) - 1; $i >= 0; $i--) {
            if ($this->days[$i]['last'] !== null) {
                return ['date' => $this->days[$i]['date'], 'rating' => $this->days[$i]['last']];
            }
        }

        return null;
    }

    /**
     * The id of the row that opens the record: its first row, when that is a log on the entry's
     * own date. Null when the record has no such row (the entry itself then stands on its date).
     */
    public function opening(string $entryDate): ?int
    {
        $first = $this->days[0] ?? null;

        return $first !== null && $first['date'] === $entryDate && $first['first_kind'] === JournalFollowupKind::Log->value
            ? $first['first_id'] : null;
    }

    /** The highest rating ever written, or null when nothing was rated. */
    public function peak(): ?int
    {
        $rated = $this->rated();

        return $rated === [] ? null : max($rated);
    }

    /**
     * The worst rating of every day from $from to $to, oldest first; null = nothing rated that day.
     *
     * @return list<array{date: string, rating: ?int}>
     */
    public function series(string $from, string $to): array
    {
        $rated = $this->rated();
        $out = [];
        foreach (Dates::range($from, $to) as $day) {
            $out[] = ['date' => $day, 'rating' => $rated[$day] ?? null];
        }

        return $out;
    }

    /**
     * Days of silence: since the newest row of any kind, or since the entry's own date when it
     * has none - but never from before the day that row (or the entry) was written. A day the
     * athlete has only just written about is not a week of saying nothing, however far back it
     * is dated. $timezone is the user's: the day of writing is their local day.
     */
    public function quietDays(JournalEntry $entry, string $today, string $timezone): int
    {
        $about = $entry->local_date->format('Y-m-d');
        $written = $entry->created_at;
        $newest = $this->days === [] ? null : $this->days[count($this->days) - 1];
        if ($newest !== null) {
            $about = max($about, $newest['date']);
            $written = $newest['written'] === null ? null : CarbonImmutable::parse($newest['written'], (string) config('app.timezone'));
        }
        $on = $written?->copy()->setTimezone($timezone)->format('Y-m-d');

        return max(0, Dates::diff($on === null ? $about : max($about, $on), $today));
    }

    /**
     * Whether to ask "is it over?": `painfree` when the newest rated days (PAINFREE_DAYS of them,
     * counted from the last reopening on) are all 0, else `silent` after SILENT_DAYS without a
     * row. Never for a closed record, and not before `ask_after`.
     */
    public function ask(JournalEntry $entry, string $today, string $timezone): ?string
    {
        if (! $entry->isTracked() || $entry->resolved) {
            return null;
        }
        $after = $entry->ask_after?->format('Y-m-d');
        if ($after !== null && $after > $today) {
            return null;
        }
        $since = $this->reopenedOn();
        $newest = [];
        foreach (array_reverse($this->rated(), true) as $date => $worst) {
            if (($since !== null && $date < $since) || count($newest) === self::PAINFREE_DAYS) {
                break;
            }
            $newest[] = $worst;
        }
        if (count($newest) === self::PAINFREE_DAYS && max($newest) === 0) {
            return 'painfree';
        }

        return $this->quietDays($entry, $today, $timezone) >= self::SILENT_DAYS ? 'silent' : null;
    }

    /**
     * The record's last day: today while it is open, the day it was resolved, and for one closed
     * without a date its newest row (or its own date). Never after today.
     */
    public function lastDay(JournalEntry $entry, string $today): string
    {
        $start = $entry->local_date->format('Y-m-d');
        if (! $entry->resolved) {
            return max($start, $today);
        }

        return max($start, min($today, $entry->resolved_on?->format('Y-m-d') ?? $this->newest() ?? $start));
    }

    /**
     * Which day of the record it is, or how many it lasted, both ends counted: of the stretch it
     * is in, so from the day it last came back when it ever did, else from its own date; to
     * today while it is open and to the day it was resolved when closed. Null for a note, a
     * weight and a record closed without a date.
     */
    public function day(JournalEntry $entry, string $today): ?int
    {
        if (! $entry->isTracked() || ($entry->resolved && $entry->resolved_on === null)) {
            return null;
        }
        $start = $entry->local_date->format('Y-m-d');
        $end = $this->lastDay($entry, $today);
        $back = $this->reopenedOn();

        return max(1, Dates::span($back !== null && $back >= $start && $back <= $end ? $back : $start, $end));
    }

    /**
     * Counts over the record's whole life: rows written about a day, days that have a rating,
     * days nothing was written for and the highest rating. Today is not an empty day while the
     * record is open (it is still to be written), and neither are the days it stood closed:
     * those strictly between a closing and the reopening after it.
     *
     * @return array{logs: int, rated_days: int, empty_days: int, peak: ?int}
     */
    public function stats(JournalEntry $entry, string $today): array
    {
        if (! $entry->isTracked()) {
            return ['logs' => 0, 'rated_days' => 0, 'empty_days' => 0, 'peak' => null];
        }
        $start = $entry->local_date->format('Y-m-d');
        $end = $this->lastDay($entry, $today);
        if (! $entry->resolved) {
            $end = Dates::shift($end, -1);
        }
        $closed = $this->closedSpans();
        $inside = fn (string $date): bool => array_filter($closed, fn (array $span) => $date >= $span[0] && $date <= $span[1]) !== [];
        $apart = 0;
        foreach ($closed as [$from, $to]) {
            $apart += Dates::span(max($from, $start), min($to, $end));
        }
        $written = count(array_filter($this->days, fn (array $d) => $d['date'] >= $start && $d['date'] <= $end && ! $inside($d['date'])));

        return [
            'logs' => $this->logs(),
            'rated_days' => count($this->rated()),
            'empty_days' => max(0, Dates::span($start, $end) - $apart - $written),
            'peak' => $this->peak(),
        ];
    }

    /**
     * The days the record stood closed before it came back: from the day after a closing to the
     * day before the next reopening. A closing and a reopening on one day leave nothing between.
     *
     * @return list<array{0: string, 1: string}> first and last day of each, oldest first
     */
    private function closedSpans(): array
    {
        $spans = [];
        $closedOn = null;
        foreach ($this->days as $day) {
            if ($day['reopened']) {
                if ($closedOn !== null && Dates::diff($closedOn, $day['date']) > 1) {
                    $spans[] = [Dates::shift($closedOn, 1), Dates::shift($day['date'], -1)];
                }
                $closedOn = null;
            }
            if ($day['last_event'] === JournalFollowupKind::Closed->value) {
                $closedOn = $day['date'];
            }
        }

        return $spans;
    }

    /** @return array<string, int> date => the worst rating of that day, oldest first, rated days only */
    private function rated(): array
    {
        $out = [];
        foreach ($this->days as $day) {
            if ($day['worst'] !== null) {
                $out[$day['date']] = $day['worst'];
            }
        }

        return $out;
    }
}
