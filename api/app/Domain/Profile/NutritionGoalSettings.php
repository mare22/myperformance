<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Nutrition\Goals;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Training\Analytics\Energy;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Models\NutritionGoal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * The daily nutrition goal's settings (`nutrition_goals`, versioned by valid_from; read by
 * Nutrition\Goals). The athlete edits the goal in force: their own base (`base_kcal`; null means
 * "estimate it from my profile"), the adjustment (negative = a deficit), the date a deficit is
 * planned to end, the macro goal (grams per kilogram, or three shares of the energy that sum to
 * 100; all empty = no macro goal) and how training is credited.
 *
 * A change is written to the row dated today in the user's time zone: made from the goal in
 * force when today has none, updated when it has. Older rows are never rewritten, so past days
 * keep the goal they had. The columns this API does not edit (activity factor, share of the
 * training credit, netting) carry over from the goal in force; its note does not, since a note
 * describes the version it was written for.
 */
final class NutritionGoalSettings
{
    /** The inclusive range of each number a client sets. */
    public const LIMITS = [
        'base_kcal' => [800, 8000],
        'adjustment_kcal' => [-2000, 2000],
        'protein_g_per_kg' => [0.1, 5],
        'fat_g_per_kg' => [0.1, 5],
        'protein_pct' => [0, 100],
        'fat_pct' => [0, 100],
        'carb_pct' => [0, 100],
    ];

    public const MACRO_MODES = ['g_per_kg', 'percent'];

    public const TRAINING_CREDITS = ['same_day', 'trailing_7', 'none'];

    /**
     * The paces the screen offers for losing or gaining weight, slowest first: how many kilocalories
     * a day the goal is under or over what the athlete spends. The steps are round numbers around
     * the common advice of about half a kilogram a week; any other adjustment is still accepted.
     */
    public const PACES = ['easy' => 250, 'moderate' => 500, 'fast' => 750];

    private const INTEGERS = ['base_kcal', 'adjustment_kcal', 'protein_pct', 'fat_pct', 'carb_pct'];

    private const DECIMALS = ['protein_g_per_kg', 'fat_g_per_kg'];

    /** What a new row takes from the goal in force besides the fields a client sets. */
    private const CARRIED = ['activity_factor', 'training_credit_pct', 'net_of_resting'];

    private const EDITABLE = ['base_kcal', 'adjustment_kcal', 'held_until', 'macro_mode', 'protein_g_per_kg', 'fat_g_per_kg',
        'protein_pct', 'fat_pct', 'carb_pct', 'training_credit'];

    /**
     * GET /api/v1/profile/nutrition-goal: the goal in force today (null before the first), what
     * Nutrition\Goals estimates the base to be from the profile (or what it lacks), and today's
     * goal as it stands, with what the screen needs to work out a goal while it is being chosen
     * (`paces`, `kcal_per_g`).
     *
     * @return array<string, mixed>
     */
    public static function show(Context $ctx): array
    {
        $goals = new Goals($ctx);
        $row = $goals->rowOn($ctx->today);
        $target = $goals->targets([$ctx->today])[$ctx->today];
        $base = $target['base'];
        $sex = $target['basis']['sex'];

        return [
            'today' => $ctx->today,
            'goal' => $row === null ? null : self::view($row),
            'estimate' => [
                'kcal' => $base['estimate_kcal'],
                'low' => $base['estimate_low'],
                'high' => $base['estimate_high'],
                'bmr_kcal' => $base['bmr']['kcal'],
                'activity_factor' => $base['activity_factor'],
                'formula' => $base['bmr']['formula'],
                // what the estimate lacks: weight_kg, height_cm, birth_date
                'missing' => $base['bmr']['missing'],
                'reason' => $base['bmr']['missing'] === [] ? null : 'profile_incomplete',
                'basis' => $target['basis'],
                // the formula has a male and a female constant: an unknown sex is computed as male, X as female
                'caveats' => $base['bmr']['missing'] !== [] ? [] : array_values(array_filter([
                    $sex === null ? 'sex_unknown_computed_as_male' : null,
                    $sex !== null && ! in_array($sex, ['M', 'F'], true) ? 'sex_other_computed_as_female' : null,
                ])),
            ],
            'day' => [
                'kcal' => $target['kcal'],
                'not_computable' => $target['not_computable'],
                'base_kcal' => $base['kcal'],
                'base_source' => $base['source'],
                'training_kcal' => $target['training']['kcal'] ?? null,
                'adjustment_kcal' => $target['adjustment_kcal'],
                'macros' => [
                    'protein_g' => $target['macros']['protein_g'],
                    'carb_g' => $target['macros']['carb_g'],
                    'fat_g' => $target['macros']['fat_g'],
                    'reason' => $target['macros']['reason'],
                ],
            ],
            'paces' => self::paces(),
            'kcal_per_g' => Energy::KCAL_PER_G,
            'limits' => self::LIMITS + ['held_until' => [$ctx->today, null]],
        ];
    }

    /**
     * PUT /api/v1/profile/nutrition-goal: field by field (a key that is present is written, null
     * clears what may be empty, an absent key stays as the goal in force has it). `updated_at`
     * (the goal's, as GET sent it) makes a change made elsewhere in between a 409 `stale`.
     * Writing what the goal in force already says writes nothing.
     *
     * @param  array<string, mixed>  $body
     */
    public static function put(Context $ctx, array $body): void
    {
        $data = self::validate($ctx, $body);

        DB::transaction(function () use ($ctx, $body, $data): void {
            /** @var NutritionGoal|null $today */
            $today = NutritionGoal::query()->where('valid_from', $ctx->today)->lockForUpdate()->first();
            $inForce = $today ?? (new Goals($ctx))->rowOn($ctx->today);
            if ($inForce !== null) {
                Stale::check($inForce, $body, fn () => self::show($ctx));
            }

            $row = $today ?? new NutritionGoal($inForce?->only([...self::EDITABLE, ...self::CARRIED]) ?? []);
            if ($today === null) {
                $row->syncOriginal();
            }
            $row->fill($data);
            self::checkMacros($row, $data);
            if ($today === null && $inForce !== null && ! $row->isDirty(self::EDITABLE)) {
                return;
            }
            if ($today !== null) {
                $today->save();

                return;
            }

            // the unique key (user, valid_from) settles two first saves of a day: the loser finds
            // the winner's row, and is told the goal changed instead of writing over it unseen
            $made = NutritionGoal::query()->createOrFirst(['valid_from' => $ctx->today], $row->getAttributes());
            if (! $made->wasRecentlyCreated) {
                throw new HttpResponseException(response()->json(
                    ['code' => 'stale', 'message' => 'The row changed since it was read.', 'current' => self::show($ctx)], 409,
                ));
            }
        });
    }

    /**
     * The paces with the kilograms a week each stands for, to one decimal: a week of the daily
     * difference over the energy of a kilogram of body mass. That energy is a convention, so the
     * figure is a rough one.
     *
     * @return list<array{key: string, kcal: int, kg_per_week: float}>
     */
    private static function paces(): array
    {
        $out = [];
        foreach (self::PACES as $key => $kcal) {
            $out[] = ['key' => $key, 'kcal' => $kcal, 'kg_per_week' => Num::round($kcal * 7 / Energy::KCAL_PER_KG_MASS, 1)];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function view(NutritionGoal $row): array
    {
        return [
            'valid_from' => $row->valid_from->format('Y-m-d'),
            'base_kcal' => $row->base_kcal,
            'activity_factor' => $row->activity_factor,
            'adjustment_kcal' => $row->adjustment_kcal,
            'held_until' => $row->held_until?->format('Y-m-d'),
            'macro_mode' => $row->macro_mode?->value ?? 'g_per_kg',
            'protein_g_per_kg' => $row->protein_g_per_kg,
            'fat_g_per_kg' => $row->fat_g_per_kg,
            'protein_pct' => $row->protein_pct,
            'fat_pct' => $row->fat_pct,
            'carb_pct' => $row->carb_pct,
            'training_credit' => $row->training_credit?->value ?? 'same_day',
            'updated_at' => Stale::stamp($row->updated_at),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> only the keys the body named, typed as the columns are
     */
    private static function validate(Context $ctx, array $body): array
    {
        $rules = [
            'held_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$ctx->today],
            'macro_mode' => ['sometimes', 'string', 'in:'.implode(',', self::MACRO_MODES)],
            'training_credit' => ['sometimes', 'string', 'in:'.implode(',', self::TRAINING_CREDITS)],
        ];
        foreach (self::LIMITS as $field => [$min, $max]) {
            $rules[$field] = ['sometimes', 'nullable', in_array($field, self::INTEGERS, true) ? 'integer' : 'numeric', "between:{$min},{$max}"];
        }
        // the adjustment is a number, never unknown: 0 is "no adjustment"
        $rules['adjustment_kcal'] = array_values(array_diff($rules['adjustment_kcal'], ['nullable']));
        Input::refuseBooleans($body, [...self::INTEGERS, ...self::DECIMALS]);
        $data = Input::validate(Input::decimals($body, self::DECIMALS), $rules);

        foreach ($data as $field => $value) {
            if ($value !== null && in_array($field, self::INTEGERS, true)) {
                $data[$field] = (int) $value;
            } elseif ($value !== null && in_array($field, self::DECIMALS, true)) {
                $data[$field] = (float) $value;
            }
        }

        return $data;
    }

    /**
     * The macro goal of the mode the row is in is whole or absent: both grams per kilogram, or
     * the three shares summing to 100. The other mode's numbers are kept as they are and unread.
     *
     * @param  array<string, mixed>  $data  the fields this write names
     */
    private static function checkMacros(NutritionGoal $row, array $data): void
    {
        $fields = ($row->macro_mode?->value ?? 'g_per_kg') === 'percent' ? ['protein_pct', 'fat_pct', 'carb_pct'] : ['protein_g_per_kg', 'fat_g_per_kg'];
        if (array_intersect([...$fields, 'macro_mode'], array_keys($data)) === []) {
            return;
        }
        $values = array_map(fn (string $field) => $row->getAttribute($field), array_combine($fields, $fields));
        $set = array_filter($values, fn ($value) => $value !== null);
        if ($set === []) {
            return;
        }
        $errors = [];
        foreach (array_diff_key($values, $set) as $field => $_) {
            $errors[$field][] = 'required';
        }
        if ($errors === [] && count($fields) === 3 && array_sum($values) !== 100) {
            $errors['carb_pct'][] = 'shares_not_100';
        }
        if ($errors !== []) {
            Input::throw($errors);
        }
    }
}
