<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Training\Payloads\Freshness;
use App\Domain\Training\Payloads\SessionQuery;
use App\Models\Activity;
use App\Models\Enums\InboxClosure;
use App\Models\InboxState;
use App\Models\SessionRpe;
use App\Models\StrengthSession;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * The To log sheet: everything waiting for the
 * athlete's input, and the state of today's check-in.
 *
 * What is OPEN is derived here on every read, never stored, from the rules shipped as data
 * (`rules`; no client restates them):
 * - an activity from its START until WINDOW_H later, over MIN_MOVING_S of moving time, not a
 *   commute, without a rating (the session RPE, or Strava's own perceived exertion) - or, for a
 *   gym sport, without any strength session yet ("exercises");
 * - today's check-in from CHECKIN_HOURS[0] to CHECKIN_HOURS[1] local while no Likert item of
 *   today is answered.
 * The window counts from the activity's start, never from when it arrived: a backfill of old
 * sessions must not flood the sheet. What the user CLOSED is the only stored fact
 * (inbox_states: saved | skipped); deleting the mark (undo) puts the question back. Save is
 * explicit (the data write and the mark are two writes), Skip is undoable, Close writes nothing.
 *
 * `items` are the pending ones, uncapped and chronological (the sheet applies `rules.cap` and
 * never re-sorts under the user); `settled` is the other half of the window (answered by the
 * data or closed by a mark), so a card closed on another device can say what was written there.
 * `checkin` is always present, due or not: a tap on the morning notification opens it after 14:00.
 * Past the window, an unrated session not skipped stays in `backlog` (BACKLOG_DAYS).
 */
final class Inbox
{
    public const WINDOW_H = 48;

    public const MIN_MOVING_S = 300;

    /** Local hours [from, until): before 04:00 the athlete is still in last night; after 14:00 a "first impression on waking" is another measurement. */
    public const CHECKIN_HOURS = [4, 14];

    public const CAP = 5;

    public const BACKLOG_DAYS = 7;

    /** What a card's figure strip may draw, in order (less the row's not_applicable), first FIGURES_SHOWN. */
    public const FIGURES = ['distance', 'moving_time', 'pace', 'elevation', 'average_heartrate', 'max_heartrate'];

    public const FIGURES_SHOWN = 5;

    /** How far behind the last sync may fall before a surface says the list may be missing sessions. */
    public const SYNC_BEHIND_H = 1.0;

    /** @return array<string, mixed> */
    public static function build(Context $ctx, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone($ctx->timezone);
        $day = $now->format('Y-m-d');
        $cutoff = $now->utc()->subHours(self::WINDOW_H);
        $backlogFrom = Dates::shift($day, -(self::BACKLOG_DAYS - 1));
        $marks = InboxState::query()->get()->keyBy('item_key');

        // a superset in SQL (the backlog's calendar days or the rolling window), split exactly below
        $rows = SessionQuery::fetch(SessionQuery::base(track: true)
            ->where('activities.moving_time_s', '>', self::MIN_MOVING_S)
            ->where(fn ($q) => $q->whereNull('activities.commute')->orWhere('activities.commute', false))
            ->where(fn ($q) => $q->where('activities.local_date', '>=', $backlogFrom)->orWhere('activities.start_utc', '>=', $cutoff))
            ->select([...SessionQuery::columns(track: true, shapes: true), 'activities.start_utc'])
            ->orderBy('activities.start_utc')->orderBy('activities.id'));
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $ratings = SessionRpe::query()->whereIn('activity_id', $ids)->get()->keyBy('activity_id');
        $gymIds = array_map(fn ($r) => (int) $r['id'], array_filter($rows, fn ($r) => in_array($r['sport_type'], Sports::GYM, true)));
        $sessions = $gymIds === [] ? collect() : StrengthSession::query()->whereIn('activity_id', $gymIds)->orderBy('id')->get()
            ->unique('activity_id')->keyBy('activity_id');

        $pending = [];
        $settled = [];
        $backlog = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse((string) $row['start_utc'], 'UTC');
            if ($start->greaterThan($now->utc())) {
                continue; // a session that has not started cannot be waiting for a rating
            }
            $id = (int) $row['id'];
            $key = InboxState::activityKey($id);
            $gym = in_array($row['sport_type'], Sports::GYM, true);
            $rating = $ratings->get($id);
            $rpe = $rating?->rpe;
            $source = $rpe !== null ? 'session' : null;
            if ($rpe === null && $row['perceived_exertion'] !== null) {
                [$rpe, $source] = [(int) round((float) $row['perceived_exertion']), 'device'];
            }
            $session = $sessions->get($id);
            $needs = [];
            if ($rpe === null) {
                $needs[] = 'rpe';
            }
            if ($gym && $session === null) {
                $needs[] = 'strength';
            }
            $have = [
                'rpe' => $rpe,
                'rpe_source' => $source,
                'note' => $rating?->note,
                'version' => $rating === null ? null : (int) ($rating->version ?? 1),
                // false on a run, where nothing is asked
                'strength' => $gym ? $session !== null : false,
                'strength_session_id' => $session === null ? null : (int) $session->getKey(),
                'strength_line' => $session === null ? null : self::firstLine($session->sentence),
            ];
            $mark = $marks->get($key);
            $at = $start->setTimezone($ctx->timezone)->toIso8601String();
            if ($start->greaterThanOrEqualTo($cutoff)) {
                if ($needs !== [] && $mark === null) {
                    $activity = self::activity($row, $gym);
                    $pending[] = [$start->getTimestamp(), $key, [
                        'key' => $key, 'kind' => 'activity', 'at' => $at, 'needs' => $needs, 'done' => null,
                        'activity' => $activity,
                        'figures' => array_slice(array_values(array_filter(self::FIGURES, fn ($f) => ! in_array($f, $activity['not_applicable'], true))), 0, self::FIGURES_SHOWN),
                        'have' => $have,
                    ]];
                } else {
                    $settled[] = [$start->getTimestamp(), $key, [
                        'key' => $key, 'kind' => 'activity', 'at' => $at, 'name' => $row['name'], 'sport_type' => $row['sport_type'],
                        'activity_id' => $id, 'needs' => $needs, 'done' => $mark?->state?->value,
                        'done_at' => $mark?->closed_at?->toIso8601String(), 'have' => $have,
                    ]];
                }
            } elseif (in_array('rpe', $needs, true) && $mark?->state !== InboxClosure::Skipped && $row['local_date'] >= $backlogFrom) {
                // past the window, still unrated and not declined: only a skip says the athlete will not rate it
                $backlog[] = ['key' => $key, 'id' => $id, 'name' => $row['name'], 'sport_type' => $row['sport_type'], 'local_date' => $row['local_date']];
            }
        }

        // today's check-in: a partial one (two of five answered) is logged
        $record = WellnessCheckin::query()->where('local_date', $day)->first();
        $answered = $record === null ? 0 : count(array_filter(WellnessCheckin::COMPOSITE, fn ($k) => $record->getAttribute($k) !== null));
        $logged = $answered > 0;
        $opens = $now->setTime(self::CHECKIN_HOURS[0], 0);
        $closes = $now->setTime(self::CHECKIN_HOURS[1], 0);
        $isOpen = $now->greaterThanOrEqualTo($opens) && $now->lessThan($closes);
        $ckey = InboxState::checkinKey($day);
        $cmark = $marks->get($ckey);
        $due = $isOpen && ! $logged && $cmark === null;
        $checkin = [
            'date' => $day,
            'logged' => $logged,
            'answered' => $answered,
            'of' => count(WellnessCheckin::COMPOSITE),
            'composite' => $record?->composite(),
            'sleep_s' => $record?->sleep_s,
            'version' => $record === null ? null : (int) ($record->version ?? 1),
            'done' => $cmark?->state?->value,
            'done_at' => $cmark?->closed_at?->toIso8601String(),
            'due' => $due,
            'window' => ['from' => $opens->toIso8601String(), 'until' => $closes->toIso8601String(), 'open' => $isOpen,
                'passed' => $now->greaterThanOrEqualTo($closes)],
        ];
        $ckItem = ['key' => $ckey, 'kind' => 'checkin', 'at' => $checkin['window']['from'], 'date' => $day];
        if ($due) {
            $pending[] = [$opens->getTimestamp(), $ckey, $ckItem + ['needs' => ['checkin'], 'done' => null,
                'have' => ['answered' => $answered, 'of' => $checkin['of']]]];
        } elseif ($logged || $cmark !== null) {
            $settled[] = [$opens->getTimestamp(), $ckey, $ckItem + ['needs' => $logged ? [] : ['checkin'],
                'done' => $cmark?->state?->value, 'done_at' => $cmark?->closed_at?->toIso8601String(),
                'have' => ['answered' => $answered, 'of' => $checkin['of']]]];
        }

        // by instant, then key: an offset changes across a DST night
        $order = fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]];
        usort($pending, $order);
        usort($settled, $order);
        $items = array_column($pending, 2);

        return [
            'generated_at' => $now->toIso8601String(),
            'date' => $day,
            'timezone' => $ctx->timezone,
            'rules' => [
                'window_hours' => self::WINDOW_H,
                'min_moving_s' => self::MIN_MOVING_S,
                'exclude_commute' => true,
                'checkin_hours' => self::CHECKIN_HOURS,
                'cap' => self::CAP,
                'backlog_days' => self::BACKLOG_DAYS,
                'figures' => self::FIGURES,
                'figures_shown' => self::FIGURES_SHOWN,
                'sync_behind_hours' => self::SYNC_BEHIND_H,
                'window_from' => 'activity_start',
            ],
            'rpe' => Fields::RPE,
            'checkin' => $checkin,
            'items' => $items,
            'pending' => count($items),
            'counts' => [
                'activities' => count(array_filter($items, fn ($i) => $i['kind'] === 'activity')),
                'checkin' => count(array_filter($items, fn ($i) => $i['kind'] === 'checkin')),
                'rpe' => count(array_filter($items, fn ($i) => in_array('rpe', $i['needs'], true))),
                'strength' => count(array_filter($items, fn ($i) => in_array('strength', $i['needs'], true))),
                'over_cap' => max(0, count($items) - self::CAP),
            ],
            'settled' => array_column($settled, 2),
            'backlog' => ['count' => count($backlog), 'days' => self::BACKLOG_DAYS, 'since' => $backlogFrom, 'sessions' => $backlog],
            'freshness' => Freshness::build($ctx),
            'caveats' => [],
        ];
    }

    /**
     * PUT /api/v1/wellness/inbox/{kind}/{ident} {state: saved | skipped}: close a question. A
     * repeated PUT is the same write (the key is the address).
     *
     * @param  array<string, mixed>  $body
     */
    public static function close(Context $ctx, string $key, array $body): WriteResult
    {
        $data = Input::validate($body, ['state' => ['required', 'string', 'in:saved,skipped']]);
        $row = InboxState::query()->where('item_key', $key)->first();
        $created = $row === null;
        if ($row === null) {
            $row = new InboxState;
            $row->item_key = $key;
        }
        $row->state = InboxClosure::from((string) $data['state']);
        $row->closed_at = now();
        try {
            $row->save();
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23505') {
                throw $e;
            }
            $row = InboxState::query()->where('item_key', $key)->firstOrFail();
            $row->state = InboxClosure::from((string) $data['state']);
            $row->closed_at = now();
            $row->save();
            $created = false;
        }

        return new WriteResult($created ? 201 : 200, ['mark' => self::markView($row)] + ['inbox' => self::build($ctx)]);
    }

    /** DELETE /api/v1/wellness/inbox/{kind}/{ident}: the undo - the question is open again (if the data still asks it). */
    public static function reopen(Context $ctx, string $key): WriteResult
    {
        $deleted = InboxState::query()->where('item_key', $key)->delete() > 0;

        return new WriteResult(200, ['reopened' => $deleted, 'key' => $key, 'inbox' => self::build($ctx)]);
    }

    /** The key of an activity (the user's, live) or a check-in date; 404 for anything else. */
    public static function key(string $kind, string $ident): string
    {
        if ($kind === 'activity') {
            abort_unless(ctype_digit($ident) && strlen($ident) <= 18 && Activity::query()->whereKey((int) $ident)->exists(), 404);

            return InboxState::activityKey((int) $ident);
        }
        abort_unless($kind === 'checkin' && Dates::valid($ident), 404);

        return InboxState::checkinKey($ident);
    }

    /** @return array<string, mixed> */
    private static function markView(InboxState $m): array
    {
        return ['key' => $m->item_key, 'state' => $m->state?->value, 'closed_at' => $m->closed_at?->toIso8601String()];
    }

    /**
     * The figures one card draws, spelt as the feed spells them (a figure the sport has not got
     * is null and named in not_applicable).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function activity(array $row, bool $gym): array
    {
        $s = SessionQuery::shape($row, true);

        return [
            'id' => $s['id'],
            'name' => $s['name'],
            'sport_type' => $s['sport_type'],
            'gym' => $gym,
            'manual' => (bool) $s['manual'],
            'local_date' => $s['local_date'],
            'start_local' => $s['start_local'] === null ? null : substr((string) $s['start_local'], 11, 5),
            'moving_time_s' => $s['moving_time_s'],
            'distance_m' => $s['distance_m'] === null || (float) $s['distance_m'] == 0.0 ? null : $s['distance_m'],
            'pace_s_per_km' => $s['pace_s_per_km'],
            'elevation_gain_m' => $s['elevation_gain_m'],
            'avg_hr' => $s['avg_hr'],
            'max_hr' => $s['max_hr'],
            'load' => $s['load'],
            'load_source' => $s['load_source'],
            'shape' => $s['shape'] ?? null,
            'shape_breaks' => $s['shape_breaks'] ?? null,
            'shape_aspect' => $s['shape_aspect'] ?? null,
            'not_applicable' => $s['not_applicable'],
            'derived' => $s['derived'],
        ];
    }

    private static function firstLine(?string $sentence): ?string
    {
        foreach (preg_split('/\R/u', (string) $sentence) ?: [] as $line) {
            if (trim($line) !== '') {
                return mb_strimwidth(trim($line), 0, 120, '…');
            }
        }

        return null;
    }
}
