<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\JournalFollowupKind;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;

/**
 * What the rows under one journal entry add up to, day by day: how many there are, the worst
 * rating of each day, the newest rating, which row opened the record, how long it has been
 * quiet and whether it is time to ask if it is over. Read for any number of entries with one
 * grouped query (load), so a list never asks per entry.
 *
 * Missing is not zero: a day without a rated row has no rating here (null in a series), and only
 * days that have one take part in "the two newest rated days".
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
     * @param  list<array{date: string, rows: int, logs: int, worst: ?int, last: ?int, first_id: int, first_kind: string, reopened: bool}>  $days  oldest first, only days that have a row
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
            ->selectRaw("count(*) filter (where kind = 'log') as logs, bool_or(kind = 'reopened') as reopened")
            // the newest rated row of the day, and the kind of its first row
            ->selectRaw('(array_agg(rating order by id desc) filter (where rating is not null))[1] as last')
            ->selectRaw('(array_agg(kind order by id))[1] as first_kind')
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

    /** Rows the athlete wrote about a day (not the closing and reopening events). */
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

    /** Days since the newest row of any kind, or since the entry's own date when it has none. */
    public function quietDays(string $entryDate, string $today): int
    {
        return max(0, Dates::diff(max($this->newest() ?? $entryDate, $entryDate), $today));
    }

    /**
     * Whether to ask "is it over?": `painfree` when the newest rated days (PAINFREE_DAYS of them,
     * counted from the last reopening on) are all 0, else `silent` after SILENT_DAYS without a
     * row. Never for a closed record, and not before `ask_after`.
     */
    public function ask(JournalEntry $entry, string $today): ?string
    {
        if (! $entry->isTracked() || $entry->resolved) {
            return null;
        }
        $after = $entry->ask_after?->format('Y-m-d');
        if ($after !== null && $after > $today) {
            return null;
        }
        $since = null;
        foreach ($this->days as $day) {
            if ($day['reopened']) {
                $since = $day['date'];
            }
        }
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

        return $this->quietDays($entry->local_date->format('Y-m-d'), $today) >= self::SILENT_DAYS ? 'silent' : null;
    }

    /**
     * The record's last day: today while it is open, the day it was resolved, and for one closed
     * without a date its newest row (or its own date).
     */
    public function lastDay(JournalEntry $entry, string $today): string
    {
        $start = $entry->local_date->format('Y-m-d');
        if (! $entry->resolved) {
            return max($start, $today);
        }

        return max($start, $entry->resolved_on?->format('Y-m-d') ?? $this->newest() ?? $start);
    }

    /**
     * Counts over the record's whole life: rows written about a day, days that have a rating,
     * days nothing was written for (today is not one of them while the record is open: it is
     * still to be written) and the highest rating.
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
        $written = count(array_filter($this->days, fn (array $d) => $d['date'] >= $start && $d['date'] <= $end));

        return [
            'logs' => $this->logs(),
            'rated_days' => count($this->rated()),
            'empty_days' => max(0, Dates::span($start, $end) - $written),
            'peak' => $this->peak(),
        ];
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
