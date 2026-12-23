<?php

declare(strict_types=1);

namespace App\Domain\Wellness\Payloads;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Wellness\Followups;
use App\Domain\Wellness\Journal;
use App\Domain\Wellness\Thread;
use App\Models\Enums\JournalSide;
use App\Models\Enums\JournalSymptom;
use App\Models\Enums\JournalTraining;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;

/**
 * One journal entry's own page: the entry, its thread (every row, newest first), the worst
 * rating of each of its last days for the bars (a day without a rated row is null, never 0), a
 * few counts over its whole life, whether to ask if it is over, and what a row may hold (the
 * scale and the choices). A note or a weight has no thread: the same shape, empty.
 */
final class JournalEntryPayload
{
    /** The bars cover at most this many days, ending on the record's last day. */
    public const SERIES_DAYS = 28;

    /** @return array<string, mixed> */
    public static function build(Context $ctx, JournalEntry $entry): array
    {
        $thread = Thread::of($entry);
        $start = $entry->local_date->format('Y-m-d');
        $opening = $thread->opening($start);
        $rows = $entry->followups()->orderByDesc('local_date')->orderByDesc('id')->get();
        $end = $thread->lastDay($entry, $ctx->today);

        return [
            'today' => $ctx->today,
            'entry' => Journal::view($entry, $ctx->today, $thread),
            'thread' => $rows->map(fn (JournalFollowup $f) => Followups::view($f, $opening))->values()->all(),
            'series' => $entry->isTracked() ? $thread->series(max($start, Dates::shift($end, -(self::SERIES_DAYS - 1))), $end) : [],
            'stats' => $thread->stats($entry, $ctx->today),
            'ask' => $thread->ask($entry, $ctx->today, $ctx->timezone),
        ] + self::choices();
    }

    /**
     * What a row may hold, for the screens that write one: the rating's scale and the keys of
     * the choices (their words are the screen's).
     *
     * @return array<string, mixed>
     */
    public static function choices(): array
    {
        return [
            'scale' => ['min' => Followups::RATING_MIN, 'max' => Followups::RATING_MAX],
            'trainings' => JournalTraining::values(),
            'symptoms' => JournalSymptom::values(),
            'sides' => JournalSide::values(),
        ];
    }
}
