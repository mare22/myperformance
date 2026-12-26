<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Models\AthleteProfile;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * "About me": the Markdown the athlete writes about themselves (`athlete_profiles.about_md`, `##`
 * sections), which the coach reads through the `athlete_profile` tool. Only the athlete writes
 * it, here; the whole text is replaced at once under the `about_version` optimistic lock.
 */
final class About
{
    /**
     * The text's size limit in UTF-8 bytes: about half of what the `athlete_profile` tool may
     * send (`ai.mcp.max_result_bytes`), which leaves the other half to the anchors, the zones,
     * the races and the JSON escapes of the text itself. Not a guarantee: a very long race list
     * can still push the answer over, and the tool then says to shorten this text.
     */
    public const MAX_BYTES = 32_000;

    /**
     * @return array{text: string, version: int, bytes: int, max_bytes: int}
     */
    public static function show(User $user): array
    {
        return self::payload($user->athleteProfile()->first());
    }

    /**
     * Replace the text. `$version` is the one the client read: another value is 409
     * `{code: "stale", message, version, current}` and nothing is written. A text over the limit
     * is 422 `{errors: {text: ["too_long"]}, bytes, max_bytes}`. The same text again writes
     * nothing and keeps the version.
     *
     * @return array{text: string, version: int, bytes: int, max_bytes: int}
     */
    public static function put(User $user, string $text, int $version): array
    {
        $text = self::normalize($text);
        if (strlen($text) > self::MAX_BYTES) {
            Input::fail('text', 'too_long', ['bytes' => strlen($text), 'max_bytes' => self::MAX_BYTES]);
        }

        return DB::transaction(function () use ($user, $text, $version) {
            // the row is one per user (a unique key): made on the first save, then locked
            $user->athleteProfile()->firstOrCreate([]);
            /** @var AthleteProfile $row */
            $row = $user->athleteProfile()->lockForUpdate()->firstOrFail();
            if ($version !== (int) $row->about_version) {
                throw new HttpResponseException(response()->json([
                    'code' => 'stale',
                    'message' => 'The text changed since that version was read.',
                    'version' => (int) $row->about_version,
                    'current' => self::payload($row),
                ], 409));
            }
            if ($text !== (string) $row->about_md) {
                $row->about_md = $text === '' ? null : $text;
                $row->about_version = (int) $row->about_version + 1;
                $row->save();
            }

            return self::payload($row);
        });
    }

    /**
     * The text as it is stored: valid UTF-8, LF line ends, no control characters but the line
     * feed and the tab, no whitespace around the whole. Everything else is kept as typed.
     */
    public static function normalize(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            Input::fail('text', 'encoding');
        }
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = preg_replace('/[^\P{Cc}\n\t]/u', '', $text) ?? Input::fail('text', 'encoding');

        return trim($text);
    }

    /** @return array{text: string, version: int, bytes: int, max_bytes: int} */
    private static function payload(?AthleteProfile $row): array
    {
        $text = (string) $row?->about_md;

        return [
            'text' => $text,
            'version' => (int) ($row?->about_version ?? 0),
            'bytes' => strlen($text),
            'max_bytes' => self::MAX_BYTES,
        ];
    }
}
