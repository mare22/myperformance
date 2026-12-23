<?php

declare(strict_types=1);

namespace App\Domain\Nutrition;

use App\Domain\Training\Analytics\Energy;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\NutritionGoal;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The daily energy goal for any set of local dates, over Analytics\Energy: the user's own
 * base_kcal outranks any estimate; the estimate is Mifflin-St Jeor x the activity factor (1.4 by default), always with
 * its range; training is the watch's calories netted at the base's per-minute rate and credited
 * per the goal's mode (same day or a trailing 7-day mean); the adjustment is the only deficit knob.
 *
 * Goals are versioned (nutrition_goals.valid_from): a day is judged by the row in force on it, a
 * day before the first row by the first row. Macro goals come only from the row: g/kg mode needs
 * both protein_g_per_kg and fat_g_per_kg (carbohydrate is the remainder), percent mode the three
 * shares; otherwise there is no macro goal (`macros.reason = no_macro_goal`), never a default.
 *
 * One read of goals, profile and activities per window, however many days it covers.
 */
final class Goals
{
    /** @var Collection<int, NutritionGoal> oldest first */
    private Collection $rows;

    private ?AthleteProfile $profile;

    public function __construct(private readonly Context $ctx)
    {
        $this->rows = NutritionGoal::query()->orderBy('valid_from')->get();
        $this->profile = AthleteProfile::query()->first();
    }

    /** The goal row in force on a day (the first one for a day before any). */
    public function rowOn(string $day): ?NutritionGoal
    {
        $found = null;
        foreach ($this->rows as $row) {
            if ($row->valid_from->format('Y-m-d') <= $day) {
                $found = $row;
            }
        }

        return $found ?? $this->rows->first();
    }

    /**
     * The settings block Analytics\Energy reads, from a goal row.
     *
     * @return array<string, mixed>
     */
    public static function settings(?NutritionGoal $row): array
    {
        if ($row === null) {
            return ['base_kcal' => null, 'activity_factor' => Energy::DEFAULT_ACTIVITY_FACTOR, 'adjustment_kcal' => 0,
                'net_of_resting' => true, 'training_credit' => 'same_day', 'training_credit_pct' => 1.0, 'macros' => ['mode' => 'g_per_kg']];
        }

        return [
            'base_kcal' => $row->base_kcal,
            'activity_factor' => $row->activity_factor,
            'adjustment_kcal' => $row->adjustment_kcal,
            'net_of_resting' => $row->net_of_resting,
            'training_credit' => $row->training_credit?->value ?? 'same_day',
            'training_credit_pct' => $row->training_credit_pct,
            'macros' => [
                'mode' => $row->macro_mode?->value ?? 'g_per_kg',
                'protein_g_per_kg' => $row->protein_g_per_kg,
                'fat_g_per_kg' => $row->fat_g_per_kg,
                'percent' => ['protein' => $row->protein_pct, 'fat' => $row->fat_pct, 'carb' => $row->carb_pct],
            ],
        ];
    }

    /** Whether the row sets a macro goal of its own (no default is ever filled in). */
    public static function hasMacroGoal(?NutritionGoal $row): bool
    {
        if ($row === null) {
            return false;
        }
        if (($row->macro_mode?->value ?? 'g_per_kg') === 'percent') {
            return $row->protein_pct !== null && $row->fat_pct !== null && $row->carb_pct !== null;
        }

        return $row->protein_g_per_kg !== null && $row->fat_g_per_kg !== null;
    }

    /**
     * The goal of every date: Energy::dailyTarget's answer plus `is_future`, `goal_row` and the
     * weight and BMR inputs in `basis`. `$totals` (per date: what was eaten) and `$unparsed`
     * (meals still waiting) make `remaining`.
     *
     * @param  list<string>  $dates
     * @param  array<string, array<string, mixed>>  $totals
     * @param  array<string, int>  $unparsed
     * @return array<string, array<string, mixed>>
     */
    public function targets(array $dates, array $totals = [], array $unparsed = []): array
    {
        if ($dates === []) {
            return [];
        }
        sort($dates);
        $groups = [];
        foreach ($dates as $day) {
            $row = $this->rowOn($day);
            $groups[$row?->getKey() ?? 0]['row'] = $row;
            $groups[$row?->getKey() ?? 0]['days'][] = $day;
        }

        $first = Dates::shift($dates[0], -(Energy::TRAILING_DAYS - 1));
        $last = $dates[count($dates) - 1];
        $activities = $this->activities($first, $last);

        $weight = $this->profile?->weight_kg;
        $out = [];
        foreach ($groups as $group) {
            /** @var NutritionGoal|null $row */
            $row = $group['row'];
            $settings = self::settings($row);
            $age = Energy::age($this->profile?->birthdate?->format('Y-m-d'), $this->profile?->birth_year, $group['days'][0]);
            $bmr = Energy::bmr($weight, $this->profile?->height_cm, $age, $this->profile?->sex);
            $base = Energy::baseEnergy($bmr, $settings);
            $perMin = Energy::baseKcalPerMinute($base, $settings);
            $credit = Energy::trainingCredit($settings);
            $lookback = $credit['mode'] === 'trailing_7' ? Energy::TRAILING_DAYS - 1 : 0;
            $spend = Energy::expenditure($activities, Dates::shift($group['days'][0], -$lookback), $last, $perMin);
            $credited = $credit['mode'] === 'none' ? [] : Energy::credited($group['days'], $spend, $credit['mode'], $credit['pct']);

            foreach ($group['days'] as $day) {
                $training = $credited[$day] ?? ['kcal' => 0.0, 'gross_kcal' => 0.0, 'mode' => 'none', 'pct' => 0.0,
                    'scale' => 'none', 'days_with_training' => 0, 'activities' => 0, 'missing_energy' => 0, 'by_sport' => []];
                $eaten = $totals[$day] ?? [];
                $pending = (int) ($unparsed[$day] ?? 0);
                $target = Energy::dailyTarget($day, $base, $training, $weight, $settings, $eaten, $pending);
                if (! self::hasMacroGoal($row)) {
                    $target['macros'] = ['mode' => $settings['macros']['mode'], 'protein_g' => null, 'carb_g' => null,
                        'fat_g' => null, 'percent' => null, 'reason' => 'no_macro_goal'];
                    $target['remaining'] = Energy::remaining($target['kcal'], $target['macros'], $eaten, $pending);
                    $target['caveats'] = array_values(array_diff($target['caveats'], ['carbs_clamped']));
                }
                $future = $day > $this->ctx->today;
                if ($future) {
                    $target['caveats'][] = 'future_training_unknown';
                }
                $target['is_future'] = $future;
                $target['goal_row'] = $row === null ? null : [
                    'id' => $row->getKey(),
                    'valid_from' => $row->valid_from->format('Y-m-d'),
                    'base_kcal' => $row->base_kcal,
                    'activity_factor' => $row->activity_factor,
                    'adjustment_kcal' => $row->adjustment_kcal,
                    'macro_mode' => $row->macro_mode?->value,
                    'protein_g_per_kg' => $row->protein_g_per_kg,
                    'fat_g_per_kg' => $row->fat_g_per_kg,
                    'protein_pct' => $row->protein_pct,
                    'fat_pct' => $row->fat_pct,
                    'carb_pct' => $row->carb_pct,
                    'training_credit' => $row->training_credit?->value,
                    'training_credit_pct' => $row->training_credit_pct,
                    'held_until' => $row->held_until?->format('Y-m-d'),
                ];
                if ($row === null) {
                    $target['caveats'][] = 'no_goal_row';
                }
                $target['basis'] = [
                    'weight_kg' => $weight,
                    'weight_source' => $weight === null ? null : 'profile',
                    'height_cm' => $this->profile?->height_cm,
                    'age' => $age,
                    'sex' => $this->profile?->sex,
                ];
                $out[$day] = $target;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Whether the training half of the goals can be trusted yet: the
     * activities in the window whose calories have not arrived, the last sync and the last activity.
     *
     * @return array<string, mixed>
     */
    public function freshness(string $start, string $end): array
    {
        $missing = Activity::query()->whereBetween('local_date', [$start, $end])->whereNull('calories')->count();
        $sync = SyncRun::query()->whereIn('status', ['ok', 'partial'])->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->value('finished_at');
        $lastActivity = Activity::query()->max('local_date');

        return [
            'last_sync_at' => $sync === null ? null : CarbonImmutable::parse($sync)->toIso8601String(),
            'last_activity_date' => $lastActivity === null ? null : substr((string) $lastActivity, 0, 10),
            'activities_missing_energy' => $missing,
            'stale' => $missing > 0,
            'reason' => $missing > 0 ? 'activities_missing_energy' : null,
        ];
    }

    /**
     * Activities as Energy::expenditure reads them, plus id and name for a day's training list.
     *
     * @return list<array<string, mixed>>
     */
    public function activities(string $start, string $end): array
    {
        return Activity::query()->whereBetween('local_date', [$start, $end])
            ->orderBy('start_utc')
            ->get(['id', 'local_date', 'sport_type', 'name', 'calories', 'moving_time_s', 'elapsed_time_s', 'distance_m'])
            ->map(fn (Activity $a) => [
                'id' => $a->getKey(),
                'local_date' => $a->local_date->format('Y-m-d'),
                'sport_type' => $a->sport_type,
                'name' => $a->name,
                'calories' => $a->calories,
                'moving_time_s' => $a->moving_time_s,
                'elapsed_time_s' => $a->elapsed_time_s,
                'distance_m' => $a->distance_m,
            ])->all();
    }
}
