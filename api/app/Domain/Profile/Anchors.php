<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Domain\Training\Payloads\Context;
use App\Models\AthleteProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The athlete's anchors (`athlete_profiles`, one row per user): sex, birth date, height, the
 * profile weight, maximum, resting and threshold heart rate, threshold pace and whether pace
 * zones are judged on grade-adjusted pace. Written by the athlete only, field by field: a key
 * that is present is written, null clears it, an absent key is left alone. Nothing is ever
 * filled in for a missing value.
 *
 * A change to one of TrainingProfiles::ANCHORS marks every activity for a new derive in the
 * same transaction (Rederive).
 */
final class Anchors
{
    /** The fields a client sets, with the inclusive range of each number. */
    public const LIMITS = [
        'height_cm' => [50, 260],
        'weight_kg' => [20, 400],
        'max_hr' => [100, 250],
        'resting_hr' => [20, 120],
        'lthr' => [80, 240],
        'threshold_pace_s_per_km' => [60, 1800],
    ];

    public const SEXES = ['M', 'F', 'X'];

    /** The earliest birth date taken. */
    public const BIRTHDATE_MIN = '1900-01-01';

    private const INTEGERS = ['max_hr', 'resting_hr', 'lthr'];

    private const DECIMALS = ['height_cm', 'weight_kg', 'threshold_pace_s_per_km'];

    /**
     * The anchors as the API shows them: every value as stored, null where nothing is on file.
     *
     * @return array<string, mixed>
     */
    public static function view(?AthleteProfile $row): array
    {
        return [
            'sex' => $row?->sex,
            'birthdate' => $row?->birthdate?->format('Y-m-d'),
            // set when an import knew only the year; a birth date outranks it
            'birth_year' => $row?->birth_year,
            'height_cm' => $row?->height_cm,
            'weight_kg' => $row?->weight_kg,
            'max_hr' => $row?->max_hr,
            'resting_hr' => $row?->resting_hr,
            'lthr' => $row?->lthr,
            'threshold_pace_s_per_km' => $row?->threshold_pace_s_per_km,
            'pace_use_gap' => $row?->pace_use_gap ?? true,
            'hr_basis' => $row?->hr_basis,
            'pace_basis' => $row?->pace_basis,
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Write the fields the body names. `updated_at` (as GET sent it) guards against an edit made
     * elsewhere in between (Stale): another value is 409 `{code: "stale", message, current}`,
     * with `current` built by `$current`; without it the fields merge unchecked.
     *
     * A birth date also sets the birth year to its year, and clearing the date clears the year.
     * Heart rates must be in order where both sides are known after the write (checkHeartRates),
     * and a changed maximum heart rate or threshold pace has the basis of the zone set in force
     * judged again (rebase).
     *
     * @param  array<string, mixed>  $body
     * @param  callable(): array<string, mixed>  $current
     * @return int how many activities were marked for a new derive
     */
    public static function put(Context $ctx, array $body, callable $current): int
    {
        $data = self::validate($ctx, $body);

        return DB::transaction(function () use ($ctx, $body, $data, $current): int {
            $row = self::locked($ctx->user, $created);
            // a row this very write made has no earlier state a client could have read
            Stale::check($created ? new AthleteProfile : $row, $body, $current);
            if (array_key_exists('birthdate', $data)) {
                $data['birth_year'] = $data['birthdate'] === null ? null : (int) substr((string) $data['birthdate'], 0, 4);
            }
            $row->fill($data);
            self::checkHeartRates($row, $data);
            self::rebase($ctx, $row);
            $row->save();

            return $row->wasChanged(TrainingProfiles::ANCHORS) ? Rederive::mark($ctx->user) : 0;
        });
    }

    /**
     * The user's one row, made when there is none (the unique key on user_id settles two first
     * saves at once), locked until the transaction ends. Every write of the anchors and of a
     * zone set takes it first, so a user's profile writes run one after another, and none
     * commits while a derive is storing a result (TrainingProfiles::lock). `$created` says
     * whether this call made the row.
     */
    public static function locked(User $user, ?bool &$created = null): AthleteProfile
    {
        TrainingProfiles::lock($user);
        $created = $user->athleteProfile()->firstOrCreate([])->wasRecentlyCreated;
        /** @var AthleteProfile $row */
        $row = $user->athleteProfile()->lockForUpdate()->firstOrFail();

        return $row;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> only the keys the body named, typed as the columns are
     */
    private static function validate(Context $ctx, array $body): array
    {
        $rules = [
            'sex' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SEXES)],
            'birthdate' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::BIRTHDATE_MIN, 'before_or_equal:'.$ctx->today],
            'pace_use_gap' => ['sometimes', 'boolean'],
        ];
        foreach (self::LIMITS as $field => [$min, $max]) {
            $rules[$field] = ['sometimes', 'nullable', in_array($field, self::INTEGERS, true) ? 'integer' : 'numeric', "between:{$min},{$max}"];
        }
        Input::refuseBooleans($body, [...self::INTEGERS, ...self::DECIMALS]);
        $data = Input::validate(Input::decimals($body, self::DECIMALS), $rules);

        foreach ($data as $field => $value) {
            if ($value === null) {
                continue;
            }
            $data[$field] = match (true) {
                in_array($field, self::INTEGERS, true) => (int) $value,
                in_array($field, self::DECIMALS, true) => (float) $value,
                $field === 'pace_use_gap' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                default => $value,
            };
        }

        return $data;
    }

    /**
     * Resting below threshold, threshold not above maximum, resting below maximum. A pair is
     * checked only when the write names one of its two heart rates, and the error goes on a
     * field the write names: numbers already on file never stand in the way of another field.
     *
     * @param  array<string, mixed>  $data  the fields this write names
     */
    private static function checkHeartRates(AthleteProfile $row, array $data): void
    {
        $errors = [];
        foreach ([
            ['resting_hr', 'lthr', true, 'resting_not_below_threshold'],
            ['lthr', 'max_hr', false, 'threshold_above_max'],
            ['resting_hr', 'max_hr', true, 'resting_not_below_max'],
        ] as [$low, $high, $strict, $code]) {
            $named = array_values(array_intersect([$low, $high], array_keys($data)));
            [$a, $b] = [$row->getAttribute($low), $row->getAttribute($high)];
            if ($named === [] || $a === null || $b === null || ($strict ? $a < $b : $a <= $b)) {
                continue;
            }
            $errors[$named[0]][] = $code;
        }
        if ($errors !== []) {
            Input::throw($errors);
        }
    }

    /**
     * The anchor a zone suggestion is computed from: the maximum heart rate, the threshold pace.
     * When one changes, what `hr_basis` / `pace_basis` say about the set in force is judged again
     * against the new suggestion: the bounds either still are exactly what the anchor gives, or
     * they are `explicit`.
     */
    private static function rebase(Context $ctx, AthleteProfile $row): void
    {
        foreach (['hr' => 'max_hr', 'pace' => 'threshold_pace_s_per_km'] as $kind => $anchor) {
            if ($row->isDirty($anchor) && ($basis = Zones::basisInForce($ctx, $kind, $row)) !== null) {
                $row->setAttribute("{$kind}_basis", $basis);
            }
        }
    }
}
