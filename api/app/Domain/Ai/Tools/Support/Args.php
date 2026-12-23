<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools\Support;

use App\Domain\Ai\ToolError;
use App\Domain\Training\Payloads\Dates;

/**
 * Schema pieces and argument helpers shared by the tools: the training filter contract
 * (Training\Payloads\Filters, one spelling everywhere) and turning checked
 * arguments into the query a payload class reads, exactly as the screens' query strings do.
 */
final class Args
{
    public const DATE = ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'];

    /** The window: a range spec or explicit dates. */
    public static function window(string $default): array
    {
        return [
            'range' => ['type' => 'string', 'maxLength' => 16, 'description' => "Window: 30d, 12w, 6m, 2y (any N + d/w/m/y), this-week, last-week, this-month, last-month, ytd, all, or a date YYYY-MM-DD (from it to today). Default {$default}. Ignored when start or end is given."],
            'start' => self::DATE + ['description' => 'First local date of an explicit window (YYYY-MM-DD).'],
            'end' => self::DATE + ['description' => 'Last local date of an explicit window (YYYY-MM-DD). Alone: the 30 days up to it.'],
        ];
    }

    /** The whole filter contract (activities, stats volume, zone time). */
    public static function filters(string $defaultSport, string $defaultRange): array
    {
        $range = fn (string $what, string $unit) => ['type' => 'number', 'description' => "{$what} ({$unit}). Only sessions that have the figure match a range."];

        return self::window($defaultRange) + [
            'sport' => ['type' => 'string', 'maxLength' => 200, 'description' => "Strava sport_type verbatim and case-sensitive (Run, TrailRun, VirtualRun, Ride, WeightTraining, Hike, Walk...), comma separated, or the aliases runs (Run,TrailRun,VirtualRun), foot (runs + Walk, Hike), strength (gym sports), all. Default {$defaultSport}. A misspelt sport matches nothing and is named in filters.unknown_sports: check it before reporting a zero."],
            'workout_type' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99, 'description' => "Strava's workout_type: 1 race, 2 long run, 3 workout, 0 default (also matches null). Rarely tagged: an empty answer usually means untagged."],
            'min_km' => $range('Shortest distance', 'km'), 'max_km' => $range('Longest distance', 'km'),
            'min_up' => $range('Least climb', 'm'), 'max_up' => $range('Most climb', 'm'),
            'min_min' => $range('Shortest moving time', 'minutes'), 'max_min' => $range('Longest moving time', 'minutes'),
            'min_hr' => $range('Lowest average heart rate', 'bpm'), 'max_hr' => $range('Highest average heart rate', 'bpm'),
            'min_load' => $range('Lowest load', 'AU'), 'max_load' => $range('Highest load', 'AU'),
            'min_if' => $range('Lowest intensity factor', 'ratio'), 'max_if' => $range('Highest intensity factor', 'ratio'),
            'min_dcpl' => $range('Lowest decoupling', '%, may be negative'), 'max_dcpl' => $range('Highest decoupling', '%, may be negative'),
            'has_gps' => ['type' => 'boolean', 'description' => 'Only sessions with (true) or without (false) GPS. Unset: both.'],
            'has_rpe' => ['type' => 'boolean', 'description' => 'Only rated (true) or unrated (false) sessions. Rated = a session RPE number, or Strava\'s perceived exertion. Unset: both.'],
            'include_commute' => ['type' => 'boolean', 'description' => 'Commutes are left out unless true.'],
            'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Activity name contains (case- and diacritics-insensitive).'],
        ];
    }

    /**
     * Checked arguments as the query string a payload class reads: numbers as text, booleans
     * as 1/0, nulls dropped.
     *
     * @param  array<string, mixed>  $args
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function query(array $args, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $args) || $args[$key] === null) {
                continue;
            }
            $value = $args[$key];
            $out[$key] = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_float($value) => rtrim(rtrim(sprintf('%.6F', $value), '0'), '.'),
                default => (string) $value,
            };
        }

        return $out;
    }

    /** A YYYY-MM-DD that is a real date, or a tool error. */
    public static function date(?string $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! Dates::valid($value)) {
            throw ToolError::of('invalid_arguments', "{$name} is not a real date (YYYY-MM-DD).");
        }

        return $value;
    }
}
