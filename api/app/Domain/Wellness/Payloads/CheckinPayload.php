<?php

declare(strict_types=1);

namespace App\Domain\Wellness\Payloads;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Wellness\Fields;
use App\Models\WellnessCheckin;

/**
 * The morning check-in: one day's record with everything
 * needed to read it or fill it in - the registry (fields, scales, flags, sore sites, the RPE
 * scale), the record or null (an unlogged day is not a bad day), the composite (only with all
 * five items), the HRV score, which values a device supplied, and each field's baseline over the
 * 30 days before (nulls excluded, with its n). The list (`checkins`) is the same records over a
 * window with the coverage, for the journal and the trends.
 */
final class CheckinPayload
{
    /** Days a list covers by default (six weeks) and at most. */
    public const LIST_DAYS = 42;

    public const MAX_LIST_DAYS = 400;

    /** @return array<string, mixed> */
    public static function day(Context $ctx, string $date): array
    {
        $row = WellnessCheckin::query()->where('local_date', $date)->first();
        $view = $row === null ? null : Fields::view($row);

        return [
            'date' => $date,
            'today' => $ctx->today,
            'is_today' => $date === $ctx->today,
            'is_future' => $date > $ctx->today,
            'timezone' => $ctx->timezone,
            'prev_date' => Dates::shift($date, -1),
            'next_date' => $date >= $ctx->today ? null : Dates::shift($date, 1),
            'registry' => Fields::registry(),
            'logged' => $view !== null && $view['answered'] > 0,
            'record' => $view,
            'version' => $view['version'] ?? null,
            'baseline' => Fields::baselines($date),
        ];
    }

    /**
     * GET /api/v1/wellness/checkins?from=&to= (default the 42 days up to today)
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function list(Context $ctx, array $query): array
    {
        $unreadable = [];
        $to = self::date($query, 'to', $unreadable) ?? $ctx->today;
        $from = self::date($query, 'from', $unreadable) ?? Dates::shift($to, -(self::LIST_DAYS - 1));
        if ($from > $to || Dates::span($from, $to) > self::MAX_LIST_DAYS) {
            $unreadable[] = 'from';
            $from = Dates::shift($to, -(self::LIST_DAYS - 1));
        }
        $rows = WellnessCheckin::query()->whereBetween('local_date', [$from, $to])->get()
            ->keyBy(fn (WellnessCheckin $c) => $c->local_date->format('Y-m-d'));
        $days = [];
        $logged = 0;
        foreach (array_reverse(Dates::range($from, $to)) as $day) {
            $row = $rows->get($day);
            $view = $row === null ? null : Fields::view($row);
            $isLogged = $view !== null && $view['answered'] > 0;
            $logged += $isLogged ? 1 : 0;
            $days[] = ['date' => $day, 'is_future' => $day > $ctx->today, 'logged' => $isLogged, 'record' => $view];
        }

        return [
            'from' => $from,
            'to' => $to,
            'today' => $ctx->today,
            'days' => $days,
            'coverage' => ['logged' => $logged, 'days' => count($days)],
            'fields' => Fields::keys(),
            'baseline' => Fields::baselines(Dates::shift(min($to, $ctx->today), 1)),
            'filters' => ['unreadable' => $unreadable],
            'basis' => 'Days newest first; a day without a check-in is unlogged (record null), never a low score. The baseline is the '
                .Fields::BASELINE_DAYS.' days up to the last day shown, nulls excluded.',
        ];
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
}
