<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\PaceZone;

/**
 * The user's zone sets as explicit bounds, versioned by valid_from (the rule the derive uses,
 * TrainingProfiles::setFor): an activity is judged by the latest set dated on or before its local
 * date, else the earliest one. Zone indices are the database's, 0-based, slowest first.
 *
 * Bounds go out as numbers: an HR zone's `hi` is exclusive and null for the open top zone; a pace
 * zone's null bound means "no limit" on that side - a fact, not a missing value.
 */
final class ZoneSets
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $hr = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $pace = [];

    private ?AthleteProfile $profile = null;

    public static function load(): self
    {
        $sets = new self;
        foreach (HrZone::query()->orderBy('valid_from')->orderBy('zone_index')->get() as $z) {
            $sets->hr[$z->valid_from->format('Y-m-d')][] = [
                'zone_index' => (int) $z->zone_index, 'name' => (string) $z->name, 'label' => $z->label,
                'unit' => 'bpm', 'lo' => (int) $z->min_bpm, 'hi' => $z->max_bpm === null ? null : (int) $z->max_bpm,
            ];
        }
        foreach (PaceZone::query()->orderBy('valid_from')->orderBy('zone_index')->get() as $z) {
            $sets->pace[$z->valid_from->format('Y-m-d')][] = [
                'zone_index' => (int) $z->zone_index, 'name' => (string) $z->name, 'label' => $z->label,
                'unit' => 's_per_km', 'fast_s_per_km' => $z->fast_s_per_km, 'slow_s_per_km' => $z->slow_s_per_km,
            ];
        }
        $sets->profile = AthleteProfile::query()->first();

        return $sets;
    }

    /**
     * The set of a model ('hr', or 'pace'/'gap', which share the pace zones) in force on a date.
     *
     * @return array{valid_from: ?string, zones: list<array<string, mixed>>}
     */
    public function on(string $model, string $date): array
    {
        $sets = $model === 'hr' ? $this->hr : $this->pace;
        $chosen = null;
        foreach (array_keys($sets) as $from) {
            if ($from <= $date) {
                $chosen = $from;
            }
        }
        $chosen ??= array_key_first($sets);

        return ['valid_from' => $chosen === null ? null : (string) $chosen, 'zones' => $chosen === null ? [] : $sets[$chosen]];
    }

    /**
     * Every valid_from of a model that is in force somewhere in [start, end].
     *
     * @return list<string>
     */
    public function setsIn(string $model, string $start, string $end): array
    {
        $out = [];
        $first = $this->on($model, $start)['valid_from'];
        if ($first !== null) {
            $out[] = $first;
        }
        foreach (array_keys($model === 'hr' ? $this->hr : $this->pace) as $from) {
            $from = (string) $from;
            if ($from > $start && $from <= $end && ! in_array($from, $out, true)) {
                $out[] = $from;
            }
        }

        return $out;
    }

    /** The zone index an HR value falls in under a set (lo inclusive, hi exclusive), or null. */
    public static function hrZoneOf(?float $bpm, array $zones): ?int
    {
        if ($bpm === null || ! is_finite($bpm)) {
            return null;
        }
        foreach ($zones as $z) {
            if ($bpm >= $z['lo'] && ($z['hi'] === null || $bpm < $z['hi'])) {
                return $z['zone_index'];
            }
        }

        return null;
    }

    /**
     * What a model's zones were measured against, as numbers.
     *
     * @return array<string, mixed>
     */
    public function basis(string $model, string $date): array
    {
        $set = $this->on($model, $date);
        $p = $this->profile;
        if ($model === 'hr') {
            return [
                'model' => 'hr', 'signal' => 'heart_rate', 'counts' => 'elapsed',
                'basis' => $p?->hr_basis, 'hr_max' => $p?->max_hr, 'hr_rest' => $p?->resting_hr,
                'hr_threshold' => $p?->lthr, 'zone_count' => count($set['zones']), 'valid_from' => $set['valid_from'],
            ];
        }

        return [
            'model' => $model, 'signal' => $model === 'gap' ? 'grade_adjusted_pace' : 'pace', 'counts' => 'moving',
            'basis' => $p?->pace_basis, 'threshold_s_per_km' => $p?->threshold_pace_s_per_km,
            'use_gap' => $p?->pace_use_gap, 'zone_count' => count($set['zones']), 'valid_from' => $set['valid_from'],
        ];
    }
}
