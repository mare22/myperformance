<?php

declare(strict_types=1);

namespace App\Domain\Push;

use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Training\Payloads\Context;
use App\Domain\Wellness\Inbox;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The morning notification: one a local day, opt-in, at the
 * minute the user chose in their own time zone. Everything is chosen to keep it from becoming
 * noise:
 *
 * - It is not sent when today's check-in is already logged or closed (saved or skipped on the
 *   To log sheet): a notification for work already done teaches that the notification is noise.
 * - It is never late: past `morning_window_minutes` after the chosen minute the day is skipped.
 * - One line: "To log: N · Today: <today's session>" (the inbox's whole count, the plan's
 *   session for today as the screens say it: "Long, steady · 18 km"), each part only when
 *   known and the count only when something waits; the badge is the count. Without the inbox
 *   (an error) it is the plain reminder - missing is not zero, so no "0" is ever claimed.
 * - A tap opens /checkin when the check-in is all that waits, else /?inbox=open (the To log
 *   sheet, the check-in first).
 * - The day is claimed before sending (users.morning_push_sent_on, one conditional UPDATE), so a
 *   job that runs twice sends once. (A move west after the message, into a zone where that date
 *   comes round again, costs the next morning's: the date is claimed already.)
 *
 * The facts come from the screens' own payloads (App\Domain\Wellness\Inbox, PlanPayload): this
 * class adds no rule of its own about what is open.
 */
final class Morning
{
    /** Whether the user's chosen minute has come today and the day is not yet claimed. */
    public static function due(User $user, ?CarbonImmutable $now = null): bool
    {
        if (! $user->morning_push_enabled) {
            return false;
        }
        $local = ($now ?? CarbonImmutable::now())->setTimezone($user->timezone ?: User::DEFAULT_TIMEZONE);
        [$h, $m] = array_map('intval', explode(':', (string) ($user->morning_push_time ?: '07:30')));
        $at = $local->setTime($h, $m);
        $sentOn = $user->morning_push_sent_on === null ? null : substr((string) $user->getRawOriginal('morning_push_sent_on'), 0, 10);

        return $local->greaterThanOrEqualTo($at)
            && $local->lessThan($at->addMinutes((int) config('push.morning_window_minutes')))
            && $sentOn !== $local->format('Y-m-d');
    }

    /**
     * Claim today and send. `force` (the test button) skips the claim and the "already checked
     * in" rule.
     *
     * @return array<string, mixed> what happened, for the log and the test endpoint
     */
    public static function send(User $user, bool $force = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone($user->timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m-d');
        if (! $force) {
            $claimed = DB::table('users')->where('id', $user->getKey())
                ->where(fn ($q) => $q->whereNull('morning_push_sent_on')->orWhere('morning_push_sent_on', '<>', $today))
                ->update(['morning_push_sent_on' => $today]);
            if ($claimed === 0) {
                return ['sent' => 0, 'date' => $today, 'skipped' => 'already_sent'];
            }
        }

        $previous = app()->getLocale();
        app()->setLocale($user->locale->value);
        try {
            return UserScope::actingAs($user, function () use ($user, $force, $now, $today): array {
                $facts = self::facts($user, $now);
                if (! $force && $facts['checkin_closed']) {
                    return ['sent' => 0, 'date' => $today, 'skipped' => $facts['checkin_logged'] ? 'checked_in' : 'checkin_closed'];
                }
                [$title, $body, $navigate] = self::text($user, $facts);
                $result = Sender::toUser($user, Sender::declarative($title, $body, $navigate, $facts['pending'], 'morning'), [
                    'ttl' => (int) config('push.morning_ttl_seconds'),
                    'topic' => 'mp-morning',
                ]);

                return ['date' => $today, 'body' => $body, 'navigate' => $navigate, 'badge' => $facts['pending'],
                    'inbox' => $facts['pending'] === null ? 'unavailable' : 'read'] + array_diff_key($result, ['results' => true]);
            });
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * What the line says, from the payloads. Any part that cannot be read is null.
     *
     * @return array{pending: ?int, only_checkin: bool, checkin_logged: bool, checkin_closed: bool, session: ?string, rest: bool}
     */
    public static function facts(User $user, CarbonImmutable $now): array
    {
        $facts = ['pending' => null, 'only_checkin' => false, 'checkin_logged' => false, 'checkin_closed' => false, 'session' => null, 'rest' => false];
        $ctx = Context::for($user);
        try {
            $inbox = Inbox::build($ctx, $now);
            $facts['pending'] = (int) $inbox['pending'];
            $facts['checkin_logged'] = (bool) $inbox['checkin']['logged'];
            $facts['checkin_closed'] = $facts['checkin_logged'] || $inbox['checkin']['done'] !== null;
            $facts['only_checkin'] = $facts['pending'] === (int) ($inbox['counts']['checkin'] ?? 0);
        } catch (Throwable $e) {
            report($e); // the reminder never fails because the inbox did: it goes out plain
        }
        try {
            $block = PlanPayload::build($ctx)['today_block'] ?? null;
            if (is_array($block) && ($block['is_today'] ?? false)) {
                $sessions = array_values(array_filter($block['sessions'] ?? [], fn ($s) => ! ($s['is_rest'] ?? false)));
                if ($sessions !== []) {
                    $facts['session'] = self::clip(self::sessionLine($sessions[0]));
                } elseif (($block['sessions'] ?? []) !== []) {
                    $facts['rest'] = true;
                }
            }
        } catch (Throwable $e) {
            Log::info('Morning push: no plan line', ['user_id' => $user->getKey(), 'error' => class_basename($e)]);
        }

        return $facts;
    }

    /**
     * @param  array{pending: ?int, only_checkin: bool, session: ?string, rest: bool}  $facts
     * @return array{0: string, 1: string, 2: string} title, body, navigate
     */
    public static function text(User $user, array $facts): array
    {
        $parts = [];
        if ($facts['pending'] !== null && $facts['pending'] > 0) {
            $parts[] = __('push.morning.inbox', ['count' => $facts['pending']]); // nothing waiting: no "0"
        }
        if ($facts['session'] !== null) {
            $parts[] = __('push.morning.today', ['session' => $facts['session']]);
        } elseif ($facts['rest']) {
            $parts[] = __('push.morning.rest');
        }
        $body = $parts === [] ? __('push.morning.plain') : implode(' · ', $parts);
        $base = rtrim((string) config('push.public_url'), '/');
        $navigate = $facts['pending'] !== null && ! $facts['only_checkin'] ? $base.'/?inbox=open' : $base.'/checkin';

        return [__('push.morning.title'), $body, $navigate];
    }

    /**
     * What the morning notification would say if it went out now, for the settings screen
     * (GET /api/v1/push/morning/preview): the same facts and words as send(), nothing sent and
     * nothing claimed. `silent` says why it would not go out today (the check-in is already
     * logged or closed); the tap's target is a path inside the app.
     *
     * @return array{title: string, body: string, path: string, badge: ?int, silent: ?string, parts: array{pending: ?int, session: ?string, rest: bool}}
     */
    public static function preview(User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $previous = app()->getLocale();
        app()->setLocale($user->locale->value);
        try {
            return UserScope::actingAs($user, function () use ($user, $now): array {
                $facts = self::facts($user, $now);
                [$title, $body, $navigate] = self::text($user, $facts);
                $base = rtrim((string) config('push.public_url'), '/');

                return [
                    'title' => $title,
                    'body' => $body,
                    'path' => str_starts_with($navigate, $base) ? (substr($navigate, strlen($base)) ?: '/') : $navigate,
                    'badge' => $facts['pending'],
                    'silent' => $facts['checkin_closed'] ? ($facts['checkin_logged'] ? 'checked_in' : 'checkin_closed') : null,
                    'parts' => ['pending' => $facts['pending'], 'session' => $facts['session'], 'rest' => $facts['rest']],
                ];
            });
        } finally {
            app()->setLocale($previous);
        }
    }

    /** The test button's notification. */
    public static function test(User $user): array
    {
        $previous = app()->getLocale();
        app()->setLocale($user->locale->value);
        try {
            return UserScope::actingAs($user, fn () => array_diff_key(Sender::toUser($user, Sender::declarative(
                __('push.test.title'), __('push.test.body'), rtrim((string) config('push.public_url'), '/').'/',
            ), ['ttl' => 600]), ['results' => true]));
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * Today's session as the screens say it (web/src/screens/plan/plan.ts title() and dose()):
     * the title without the prose's closing full stop, then the dose in the user's numbers -
     * "Long, steady · 18 km", "8–10 km", "up to 8 km", "45 min". The dose is the plan's own
     * fields, else the file's dose text read the plan file's way, else the text as written.
     *
     * @param  array<string, mixed>  $s  a PlanPayload session
     */
    public static function sessionLine(array $s): ?string
    {
        $title = preg_replace('/\.$/u', '', trim((string) ($s['title'] ?? ''))) ?? '';
        $fields = ['distance_min_m', 'distance_max_m', 'duration_min_s', 'duration_max_s'];
        $dose = $s;
        $text = trim((string) ($s['dose_text'] ?? ''));
        if (array_filter(array_intersect_key($s, array_flip($fields)), fn ($v) => $v !== null) === [] && $text !== '') {
            [$parsed, $error] = TrainingPlanFile::parseDose($text);
            $dose = $error === null ? $parsed + $s : $s;
        }
        $said = self::dose($dose) ?? ($text !== '' && $text !== $title ? $text : null);
        $line = implode(' · ', array_filter([$title, $said], fn ($v) => $v !== null && $v !== ''));

        return $line !== '' ? $line : null;
    }

    /** @param  array<string, mixed>  $s */
    private static function dose(array $s): ?string
    {
        $ceiling = (bool) ($s['is_ceiling'] ?? false);
        foreach ([['distance_min_m', 'distance_max_m', 'km'], ['duration_min_s', 'duration_max_s', 'min']] as [$a, $b, $unit]) {
            $lo = isset($s[$a]) ? (float) $s[$a] : null;
            $hi = isset($s[$b]) ? (float) $s[$b] : null;
            if ($lo === null && $hi === null) {
                continue;
            }
            // km with one decimal when not whole, minutes whole (plan.ts dose())
            $n = fn (float $v): string => $unit === 'km'
                ? self::number($v / 1000, fmod($v, 1000.0) === 0.0 ? 0 : 1)
                : self::number($v / 60, 0);
            if ($ceiling || $lo === null) {
                return __('push.morning.ceiling', ['v' => $n($hi ?? $lo).' '.$unit]);
            }
            if ($hi === null || $hi === $lo) {
                return $n($lo).' '.$unit;
            }

            return $n($lo).'–'.$n($hi).' '.$unit;
        }

        return null;
    }

    /**
     * A number in the user's locale as Intl prints it on the screens (sr-Latn-RS: 1.234,5;
     * en-GB: 1,234.5). Written out, not NumberFormatter: the container's ICU has no Serbian data.
     */
    private static function number(float $value, int $digits): string
    {
        [$thousands, $decimal] = app()->getLocale() === 'en' ? [',', '.'] : ['.', ','];

        return number_format($value, $digits, $decimal, $thousands);
    }

    /** A session name cut to fit the lock screen, and saying so. */
    private static function clip(?string $text, int $width = 60): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strlen($text) <= $width ? $text : rtrim(mb_substr($text, 0, $width - 1)).'…';
    }
}
