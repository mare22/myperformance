<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\ZoneSets;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\PaceZone;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The athlete's heart-rate and pace zone sets (`hr_zones`, `pace_zones`): explicit bounds,
 * versioned by valid_from, read by ZoneSets and TrainingProfiles. A set is written whole:
 *
 *  - `new`: a set valid from today in the user's time zone; older activities keep the zones
 *    they were judged by. A second save on the same day rewrites that day's set.
 *  - `replace`: the set in force today is rewritten in place: a correction, which changes how
 *    the activities it covers are judged.
 *  - the first set ever is dated on the earliest activity (today without one), whatever the mode.
 *
 * Bounds are ascending and contiguous. Heart rate, slowest first: each zone's `lo` (inclusive)
 * is the `hi` (exclusive) of the one below, and the top zone's `hi` is null. Pace, slowest
 * first: each zone's `slow_s_per_km` is the `fast_s_per_km` of the one below, the slowest
 * zone's slow bound and the fastest zone's fast bound are null.
 *
 * Every write that changes a bound marks the activities the set judges for a new derive in the
 * same transaction (Rederive); a name or a label alone derives nothing again. A write also
 * records on the profile what the bounds in force came from (`hr_basis` / `pace_basis`): the
 * suggestion's basis when they are exactly the suggestion computed from the anchor on file (the
 * maximum heart rate, the threshold pace), otherwise `explicit` (Anchors judges it again when
 * that anchor changes).
 */
final class Zones
{
    public const KINDS = ['hr', 'pace'];

    /**
     * How many zones a set may have. Five is what the theme has colours for (a sixth zone would
     * share the fifth's on every chart); three is the smallest scheme in use.
     */
    public const MIN_ZONES = 3;

    public const MAX_ZONES = 5;

    /** The highest heart-rate bound, bpm (the maximum heart rate's own limit). */
    public const HR_MAX_BPM = 250;

    /** The range of a pace bound, seconds per km (the threshold pace's own limits). */
    public const PACE_MIN = 60;

    public const PACE_MAX = 1800;

    public const BASIS_EXPLICIT = 'explicit';

    /** The columns that hold a zone's bounds, per kind. */
    private const BOUNDS = ['hr' => ['min_bpm', 'max_bpm'], 'pace' => ['fast_s_per_km', 'slow_s_per_km']];

    /**
     * One kind's sets as the settings screen reads them: the set in force today (by the readers'
     * own rule), every set's valid_from, and the suggestion from the anchor on file. Heart rate
     * also carries the suggestion's `scheme`, so the screen can show the zones of a maximum heart
     * rate that is not saved yet.
     *
     * @return array<string, mixed>
     */
    public static function view(Context $ctx, string $kind, ZoneSets $sets, ?AthleteProfile $profile): array
    {
        $current = $sets->on($kind, $ctx->today);

        return [
            'valid_from' => $current['valid_from'],
            'zones' => $current['zones'],
            'sets' => self::dates($kind),
            'suggestion' => ZoneSuggestion::for($kind, $profile),
            'suggestion_reason' => ZoneSuggestion::reason($kind, $profile),
        ] + ($kind === 'hr' ? ['scheme' => ZoneSuggestion::hrScheme()] : []);
    }

    /**
     * PUT /api/v1/profile/zones/{kind} {mode, zones[]}
     *
     * @param  array<string, mixed>  $body
     * @return int how many activities were marked for a new derive
     */
    public static function put(Context $ctx, string $kind, array $body): int
    {
        $data = Input::validate($body, [
            'mode' => ['required', 'string', 'in:new,replace'],
            'zones' => ['required', 'array', 'list', 'min:'.self::MIN_ZONES, 'max:'.self::MAX_ZONES],
            'zones.*' => ['array'],
        ]);
        // the body's own list, in its own order: the validator's copy keeps only the keys it knows
        $rows = $kind === 'hr' ? self::hrRows($body['zones']) : self::paceRows($body['zones']);

        return DB::transaction(function () use ($ctx, $kind, $data, $rows): int {
            $profile = Anchors::locked($ctx->user);
            $class = self::model($kind);
            $dates = self::dates($kind);
            $validFrom = match (true) {
                $dates === [] => self::firstActivityDate() ?? $ctx->today,
                $data['mode'] === 'new' => $ctx->today,
                default => self::inForce($dates, $ctx->today),
            };

            // only a bound changes how an activity is judged: a new name or label is saved, and
            // derives nothing again
            $existing = $class::query()->where('valid_from', $validFrom)->get()->keyBy('zone_index');
            $changed = false;
            foreach ($rows as $index => $attributes) {
                $zone = $existing->pull($index);
                if ($zone === null) {
                    $class::query()->create(['valid_from' => $validFrom, 'zone_index' => $index] + $attributes);
                    $changed = true;

                    continue;
                }
                $zone->fill($attributes);
                if ($zone->isDirty(self::BOUNDS[$kind])) {
                    $changed = true;
                    if ($kind === 'pace') {
                        // typed bounds: the percentages an import may have left describe other numbers
                        $zone->fill(['pct_threshold_speed_min' => null, 'pct_threshold_speed_max' => null]);
                    }
                }
                $zone->save();
            }
            foreach ($existing as $surplus) {
                $surplus->delete();
                $changed = true;
            }

            $profile->setAttribute("{$kind}_basis", self::basisOf($kind, $rows, $profile));
            $profile->save();

            // the earliest set also judges every activity older than it
            return $changed ? Rederive::mark($ctx->user, self::dates($kind)[0] === $validFrom ? null : $validFrom) : 0;
        });
    }

    /**
     * DELETE /api/v1/profile/zones/{kind}/{valid_from}: one whole set. The only set of a kind is
     * kept (409 `last_set`); a date without a set is a 404.
     *
     * @return int how many activities were marked for a new derive
     */
    public static function delete(Context $ctx, string $kind, string $validFrom): int
    {
        return DB::transaction(function () use ($ctx, $kind, $validFrom): int {
            $profile = Anchors::locked($ctx->user);
            $dates = self::dates($kind);
            if (! in_array($validFrom, $dates, true)) {
                throw new NotFoundHttpException;
            }
            if (count($dates) === 1) {
                throw new HttpResponseException(response()->json([
                    'code' => 'last_set',
                    'message' => 'The only zone set cannot be deleted; replace its bounds instead.',
                ], 409));
            }
            if (self::inForce($dates, $ctx->today) === $validFrom) {
                // the basis described the set that goes; where the next one came from is not on file
                $profile->setAttribute("{$kind}_basis", null);
                $profile->save();
            }
            self::model($kind)::query()->where('valid_from', $validFrom)->delete();

            // activities from that date on fall to the set before it; without one, all to the next
            return Rederive::mark($ctx->user, $dates[0] === $validFrom ? null : $validFrom);
        });
    }

    /**
     * What the bounds of the set in force today came from, judged against the anchors on
     * `$profile` as it stands (saved or about to be): the suggestion's basis when they are exactly
     * the suggestion, otherwise `explicit`. Null without any set.
     */
    public static function basisInForce(Context $ctx, string $kind, AthleteProfile $profile): ?string
    {
        $dates = self::dates($kind);
        if ($dates === []) {
            return null;
        }
        $rows = self::model($kind)::query()->where('valid_from', self::inForce($dates, $ctx->today))->orderBy('zone_index')
            ->get(self::BOUNDS[$kind])->map(fn ($zone) => $zone->only(self::BOUNDS[$kind]))->all();

        return self::basisOf($kind, $rows, $profile);
    }

    /**
     * Every valid_from of a kind, ascending.
     *
     * @return list<string>
     */
    public static function dates(string $kind): array
    {
        return self::model($kind)::query()->distinct()->orderBy('valid_from')->pluck('valid_from')
            ->map(fn ($date) => substr((string) $date, 0, 10))->values()->all();
    }

    /** @return class-string<HrZone|PaceZone> */
    private static function model(string $kind): string
    {
        return $kind === 'hr' ? HrZone::class : PaceZone::class;
    }

    /**
     * The set in force on a date, as ZoneSets and TrainingProfiles choose it: the latest dated on
     * or before it, else the earliest.
     *
     * @param  non-empty-list<string>  $dates  ascending
     */
    private static function inForce(array $dates, string $date): string
    {
        $chosen = $dates[0];
        foreach ($dates as $from) {
            if ($from <= $date) {
                $chosen = $from;
            }
        }

        return $chosen;
    }

    /** The local date of the user's earliest activity, deleted ones included (as the import dates a first set). */
    private static function firstActivityDate(): ?string
    {
        $first = Activity::withTrashed()->min('local_date');

        return $first === null ? null : substr((string) $first, 0, 10);
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     * @return list<array<string, mixed>> hr_zones attributes, by zone_index
     */
    private static function hrRows(array $zones): array
    {
        foreach ($zones as $i => $zone) {
            Input::refuseBooleans($zone, ['lo', 'hi'], "zones.{$i}.");
        }
        Input::validate(['zones' => $zones], self::textRules() + [
            'zones.*.lo' => ['required', 'integer', 'between:0,'.self::HR_MAX_BPM],
            'zones.*.hi' => ['nullable', 'integer', 'between:1,'.self::HR_MAX_BPM],
        ]);

        $errors = [];
        $rows = [];
        $top = count($zones) - 1;
        foreach ($zones as $i => $zone) {
            $lo = (int) $zone['lo'];
            $hi = isset($zone['hi']) ? (int) $zone['hi'] : null;
            if ($i === $top && $hi !== null) {
                $errors["zones.{$i}.hi"][] = 'must_be_open';
            } elseif ($i < $top && $hi === null) {
                $errors["zones.{$i}.hi"][] = 'required';
            } elseif ($hi !== null && $hi <= $lo) {
                $errors["zones.{$i}.hi"][] = 'not_above_lower_bound';
            }
            if ($i > 0 && $lo !== $rows[$i - 1]['max_bpm']) {
                $errors["zones.{$i}.lo"][] = 'not_contiguous';
            }
            $rows[] = self::text($zone, 'Z'.($i + 1)) + ['min_bpm' => $lo, 'max_bpm' => $hi];
        }
        if ($errors !== []) {
            Input::throw($errors);
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     * @return list<array<string, mixed>> pace_zones attributes, by zone_index
     */
    private static function paceRows(array $zones): array
    {
        foreach ($zones as $i => $zone) {
            Input::refuseBooleans($zone, self::BOUNDS['pace'], "zones.{$i}.");
            $zones[$i] = Input::decimals($zone, self::BOUNDS['pace']);
        }
        $bound = ['nullable', 'numeric', 'between:'.self::PACE_MIN.','.self::PACE_MAX];
        Input::validate(['zones' => $zones], self::textRules() + [
            'zones.*.fast_s_per_km' => $bound,
            'zones.*.slow_s_per_km' => $bound,
        ]);

        $errors = [];
        $rows = [];
        $top = count($zones) - 1;
        foreach ($zones as $i => $zone) {
            $fast = isset($zone['fast_s_per_km']) ? (float) $zone['fast_s_per_km'] : null;
            $slow = isset($zone['slow_s_per_km']) ? (float) $zone['slow_s_per_km'] : null;
            if ($i === $top && $fast !== null) {
                $errors["zones.{$i}.fast_s_per_km"][] = 'must_be_open';
            } elseif ($i < $top && $fast === null) {
                $errors["zones.{$i}.fast_s_per_km"][] = 'required';
            } elseif ($fast !== null && $slow !== null && $fast >= $slow) {
                $errors["zones.{$i}.fast_s_per_km"][] = 'not_faster_than_slow_bound';
            }
            if ($i === 0 && $slow !== null) {
                $errors["zones.{$i}.slow_s_per_km"][] = 'must_be_open';
            } elseif ($i > 0 && $slow !== $rows[$i - 1]['fast_s_per_km']) {
                $errors["zones.{$i}.slow_s_per_km"][] = 'not_contiguous';
            }
            $rows[] = self::text($zone, 'P'.($i + 1)) + ['fast_s_per_km' => $fast, 'slow_s_per_km' => $slow];
        }
        if ($errors !== []) {
            Input::throw($errors);
        }

        return $rows;
    }

    /** @return array<string, list<string>> */
    private static function textRules(): array
    {
        return [
            'zones.*.name' => ['nullable', 'string', 'max:16'],
            'zones.*.label' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @return array{name: string, label: ?string}
     */
    private static function text(array $zone, string $defaultName): array
    {
        return ['name' => (string) ($zone['name'] ?? $defaultName), 'label' => $zone['label'] ?? null];
    }

    /**
     * The basis of a set's rows: the suggestion's when they have exactly the bounds the
     * anchors on `$profile` give, otherwise `explicit`.
     *
     * @param  list<array<string, mixed>>  $rows  table attributes, by zone_index
     */
    private static function basisOf(string $kind, array $rows, AthleteProfile $profile): string
    {
        $suggestion = ZoneSuggestion::for($kind, $profile);
        if ($suggestion === null) {
            return self::BASIS_EXPLICIT;
        }
        [$low, $high] = $kind === 'hr' ? ['lo', 'hi'] : self::BOUNDS['pace'];
        [$from, $to] = self::BOUNDS[$kind];
        $bounds = static fn (array $zones, string $a, string $b) => array_map(
            static fn (array $z) => [$z[$a] === null ? null : (float) $z[$a], $z[$b] === null ? null : (float) $z[$b]], $zones,
        );

        return $bounds($suggestion['zones'], $low, $high) === $bounds($rows, $from, $to) ? $suggestion['basis'] : self::BASIS_EXPLICIT;
    }
}
