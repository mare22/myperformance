<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * A run's shape and its map track.
 *
 * A shape is not a map: every route is normalised into its own 0..1000 box (y flipped for
 * SVG), so nothing in it is georeferenced - routes start at home. The cached 1 Hz stream is
 * the source and Strava's ~300-point summary polyline the fallback. A route drawn over itself
 * (a loop run forty times) is cut into stretches of new ground with the pen lifted between
 * them (`trace_breaks`), never simplified into a star. The map track keeps real coordinates,
 * reduced by Ramer-Douglas-Peucker at half a pixel of the deepest basemap zoom.
 *
 * Points are [lat, lng] (degrees) or [x, y] (metres, east and north) pairs.
 */
final class Route
{
    public const TRACE_POINTS = 96;

    public const EARTH_M = 6371000.0;

    public const RESAMPLE_M = 6.0;

    public const EPS_MAX_M = 500.0;

    public const STREAM_MIN_PTS = 60;

    public const OVERLAP_RATIO = 8.0;

    public const OVERLAP_CELL_M = 12.0;

    public const OVERLAP_LAG_PTS = 40;

    public const OVERLAP_MIN_RUN_M = 80.0;

    public const OVERLAP_BRIDGE_M = 40.0;

    public const MIN_RUN_PTS = 4;

    public const BOX = 1000;

    /** The map tolerance in metres: half a pixel at the basemap's deepest zoom. */
    public const MAP_EPS_M = 2.5;

    /** How many points a map track keeps. */
    public const MAP_TRACK_POINTS = 1200;

    /**
     * Google's encoded polyline into [lat, lng] pairs.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function decodePolyline(?string $encoded): array
    {
        $encoded ??= '';
        $points = [];
        $index = 0;
        $lat = 0;
        $lng = 0;
        $length = strlen($encoded);
        while ($index < $length) {
            foreach (['lat', 'lng'] as $target) {
                $shift = 0;
                $result = 0;
                while ($index < $length) {
                    $byte = ord($encoded[$index]) - 63;
                    $index++;
                    $result |= ($byte & 0x1F) << $shift;
                    $shift += 5;
                    if ($byte < 0x20) {
                        break;
                    }
                }
                $delta = ($result & 1) ? ~($result >> 1) : ($result >> 1);
                if ($target === 'lat') {
                    $lat += $delta;
                } else {
                    $lng += $delta;
                }
            }
            $points[] = [$lat / 1e5, $lng / 1e5];
        }

        return $points;
    }

    /**
     * Ramer-Douglas-Peucker, iterative; the indices of the points kept, in order.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<int>
     */
    public static function simplifyIndices(array $points, float $epsilon): array
    {
        return self::rdp(array_column($points, 0), array_column($points, 1), $epsilon);
    }

    /**
     * The RDP pass over coordinate columns: the squared distance to the segment inlined, the
     * operations in a fixed order, so a tie always breaks the same way.
     *
     * @param  list<float>  $xs
     * @param  list<float>  $ys
     * @return list<int>
     */
    private static function rdp(array $xs, array $ys, float $epsilon): array
    {
        $n = count($xs);
        if ($n < 3) {
            return $n === 0 ? [] : range(0, $n - 1);
        }
        $keep = array_fill(0, $n, false);
        $keep[0] = true;
        $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        $eps2 = $epsilon * $epsilon;
        while ($stack !== []) {
            [$first, $last] = array_pop($stack);
            $ax = $xs[$first];
            $ay = $ys[$first];
            $dx = $xs[$last] - $ax;
            $dy = $ys[$last] - $ay;
            $worst = 0.0;
            $worstAt = -1;
            if ($dx == 0 && $dy == 0) {
                for ($i = $first + 1; $i < $last; $i++) {
                    $d = ($xs[$i] - $ax) ** 2 + ($ys[$i] - $ay) ** 2;
                    if ($d > $worst) {
                        $worst = $d;
                        $worstAt = $i;
                    }
                }
            } else {
                $den = $dx * $dx + $dy * $dy;
                for ($i = $first + 1; $i < $last; $i++) {
                    $px = $xs[$i];
                    $py = $ys[$i];
                    $t = (($px - $ax) * $dx + ($py - $ay) * $dy) / $den;
                    $t = $t < 0.0 ? 0.0 : ($t > 1.0 ? 1.0 : $t);
                    $d = ($px - ($ax + $t * $dx)) ** 2 + ($py - ($ay + $t * $dy)) ** 2;
                    if ($d > $worst) {
                        $worst = $d;
                        $worstAt = $i;
                    }
                }
            }
            if ($worst > $eps2 && $worstAt > 0) {
                $keep[$worstAt] = true;
                $stack[] = [$first, $worstAt];
                $stack[] = [$worstAt, $last];
            }
        }

        return array_keys(array_filter($keep));
    }

    /**
     * Simplify to at most `$budget` points by binary search on epsilon (28 passes); indices kept.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<int>
     */
    public static function fitIndices(array $points, int $budget, float $hi = self::EPS_MAX_M): array
    {
        $all = $points === [] ? [] : range(0, count($points) - 1);
        if (count($points) <= $budget) {
            return $all;
        }
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        $lo = 0.0;
        $best = $all;
        for ($k = 0; $k < 28; $k++) {
            $mid = ($lo + $hi) / 2;
            $out = self::rdp($xs, $ys, $mid);
            if (count($out) > $budget) {
                $lo = $mid;
            } else {
                $best = $out;
                $hi = $mid;
            }
        }

        return $best;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function fit(array $points, int $budget, float $hi = self::EPS_MAX_M): array
    {
        return array_map(static fn (int $i) => $points[$i], self::fitIndices($points, $budget, $hi));
    }

    /**
     * Reduce a track to `$budget` points at the map tolerance and hand back real coordinates:
     * one RDP pass at MAP_EPS_M, the epsilon search only as a backstop on what is left.
     *
     * @param  list<array{0: float, 1: float}>  $points  [lat, lng]
     * @return list<array{0: float, 1: float}>
     */
    public static function simplifyLatLng(array $points, int $budget = self::MAP_TRACK_POINTS): array
    {
        if (count($points) <= $budget) {
            return $points;
        }
        $projected = self::project($points);
        $kept = self::simplifyIndices($projected, self::MAP_EPS_M);
        if (count($kept) > $budget) {
            $sub = array_map(static fn (int $i) => $projected[$i], $kept);
            $kept = array_map(static fn (int $j) => $kept[$j], self::fitIndices($sub, $budget));
        }
        $out = array_map(static fn (int $i) => $points[$i], $kept);

        return $out ?: array_slice($points, 0, $budget);
    }

    /**
     * [lat, lng] degrees into [x, y] metres (east, north), longitude scaled by cos(mean latitude).
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function project(array $points): array
    {
        $midLat = Num::pySum(array_map(static fn (array $p) => $p[0], $points)) / count($points);
        $k = Num::cos(Num::radians($midLat)) ?: 1.0;
        $out = [];
        foreach ($points as [$lat, $lng]) {
            $out[] = [Num::radians($lng) * $k * self::EARTH_M, Num::radians($lat) * self::EARTH_M];
        }

        return $out;
    }

    /** @param array{0: float, 1: float} $a @param array{0: float, 1: float} $b */
    public static function distance(array $a, array $b): float
    {
        return Num::hypot($b[0] - $a[0], $b[1] - $a[1]);
    }

    /** @param list<array{0: float, 1: float}> $points */
    public static function pathLength(array $points): float
    {
        $parts = [];
        $n = count($points);
        for ($i = 0; $i < $n - 1; $i++) {
            $parts[] = self::distance($points[$i], $points[$i + 1]);
        }

        return Num::pySum($parts);
    }

    /** @param list<array{0: float, 1: float}> $points */
    public static function diagonal(array $points): float
    {
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);

        return Num::hypot(max($xs) - min($xs), max($ys) - min($ys));
    }

    /**
     * One point every `$step` metres of travel (plus the last point).
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function resample(array $points, float $step = self::RESAMPLE_M): array
    {
        if ($points === []) {
            return [];
        }
        $out = [$points[0]];
        $n = count($points);
        for ($i = 1; $i < $n; $i++) {
            if (self::distance($out[count($out) - 1], $points[$i]) >= $step) {
                $out[] = $points[$i];
            }
        }
        $last = $points[$n - 1];
        $tail = $out[count($out) - 1];
        if (count($out) > 1 && ($tail[0] != $last[0] || $tail[1] != $last[1])) {
            $out[] = $last;
        }

        return $out;
    }

    /**
     * The path with its own repeats taken out: sub-paths of ground not covered before (a point
     * counts as new while its 12 m cell, or a neighbour, was first entered within the last
     * 40 points), stretches under 80 m dropped, ends within 40 m joined.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<list<array{0: float, 1: float}>>
     */
    public static function novelRuns(
        array $points,
        float $cell = self::OVERLAP_CELL_M,
        int $lag = self::OVERLAP_LAG_PTS,
        float $minLen = self::OVERLAP_MIN_RUN_M,
        float $bridge = self::OVERLAP_BRIDGE_M,
    ): array {
        if (count($points) < 3) {
            return $points === [] ? [] : [$points];
        }
        $keys = [];
        $first = [];
        foreach ($points as $i => $p) {
            $kx = (int) Num::floorDiv($p[0], $cell);
            $ky = (int) Num::floorDiv($p[1], $cell);
            $keys[$i] = [$kx, $ky];
            $first["{$kx}:{$ky}"] ??= $i;
        }
        $runs = [];
        $current = [];
        foreach ($points as $i => $p) {
            [$kx, $ky] = $keys[$i];
            $seenAt = null;
            for ($dx = -1; $dx <= 1; $dx++) {
                for ($dy = -1; $dy <= 1; $dy++) {
                    $at = $first[($kx + $dx).':'.($ky + $dy)] ?? null;
                    if ($at !== null && ($seenAt === null || $at < $seenAt)) {
                        $seenAt = $at;
                    }
                }
            }
            $seenAt ??= $i;
            if ($seenAt >= $i - $lag) {
                $current[] = $p;
            } elseif ($current !== []) {
                $runs[] = $current;
                $current = [];
            }
        }
        if ($current !== []) {
            $runs[] = $current;
        }
        $runs = array_values(array_filter($runs,
            static fn (array $r) => count($r) >= 3 && self::pathLength($r) >= $minLen));

        $merged = [];
        foreach ($runs as $run) {
            $m = count($merged);
            if ($m > 0 && self::distance($merged[$m - 1][count($merged[$m - 1]) - 1], $run[0]) <= $bridge) {
                array_push($merged[$m - 1], ...$run);
            } else {
                $merged[] = $run;
            }
        }

        return $merged;
    }

    /**
     * One route as a flat integer list in a 0..1000 box, y flipped for SVG; null when there is
     * no drawable route. `$latlng` is the stream (preferred from STREAM_MIN_PTS points), the
     * polyline the fallback.
     *
     * @param  list<array<int, float|int>>|null  $latlng
     * @return array{trace: list<int>, trace_pts: int, trace_aspect: ?float, trace_breaks: list<int>, trace_basis: string, trace_overlap: float, trace_span_m: int}|null
     */
    public static function trace(?string $polyline, int $budget = self::TRACE_POINTS, ?array $latlng = null): ?array
    {
        $points = [];
        foreach ($latlng ?? [] as $p) {
            if (is_array($p) && count($p) >= 2) {
                $p = array_values($p);
                $points[] = [(float) $p[0], (float) $p[1]];
            }
        }
        $basis = 'stream';
        if (count($points) < self::STREAM_MIN_PTS) {
            $points = self::decodePolyline($polyline ?? '');
            $basis = 'polyline';
        }
        if (count($points) < 8) {
            return null;
        }

        $projected = self::resample(self::project($points));
        if (count($projected) < 4) {
            return null;
        }
        $diagonal = self::diagonal($projected);
        $overlap = $diagonal > 0 ? self::pathLength($projected) / $diagonal : 0.0;

        $runs = $overlap >= self::OVERLAP_RATIO && $basis === 'stream' ? self::novelRuns($projected) : [$projected];
        $runs = array_values(array_filter($runs, static fn (array $r) => count($r) >= 2)) ?: [$projected];

        $total = array_sum(array_map('count', $runs));
        $fitted = array_map(
            static fn (array $run) => self::fit($run, max(self::MIN_RUN_PTS, Num::roundInt($budget * count($run) / $total))),
            $runs,
        );

        $xs = [];
        $ys = [];
        foreach ($fitted as $run) {
            foreach ($run as [$x, $y]) {
                $xs[] = $x;
                $ys[] = $y;
            }
        }
        $minX = min($xs);
        $minY = min($ys);
        $spanX = max($xs) - $minX;
        $spanY = max($ys) - $minY;
        $span = max($spanX, $spanY);
        if ($span <= 0) {
            return null;
        }
        $offX = ($span - $spanX) / 2;
        $offY = ($span - $spanY) / 2;
        $flat = [];
        $breaks = [];
        foreach ($fitted as $run) {
            if ($flat !== []) {
                $breaks[] = intdiv(count($flat), 2);
            }
            foreach ($run as [$x, $y]) {
                $flat[] = Num::roundInt(($x - $minX + $offX) / $span * self::BOX);
                $flat[] = self::BOX - Num::roundInt(($y - $minY + $offY) / $span * self::BOX);
            }
        }

        return [
            'trace' => $flat,
            'trace_pts' => intdiv(count($flat), 2),
            'trace_aspect' => $spanY ? Num::round($spanX / $spanY, 3) : null,
            'trace_breaks' => $breaks,
            'trace_basis' => $basis,
            'trace_overlap' => Num::round($overlap, 1),
            'trace_span_m' => Num::roundInt($span),
        ];
    }

    /**
     * The stored track row for one activity: the map track at
     * real coordinates (rounded to 5 decimals), its bounds [min lng, min lat, max lng, max lat],
     * where it came from, and the card shape. No GPS at all is a row of nulls with 0 points.
     *
     * A stream has one entry per sample, and it is null for a second without a GPS fix (a Garmin
     * file has those: the start indoors, a tunnel). Such a second is left out, never drawn as
     * 0,0: the line joins the points on either side of it.
     *
     * @param  list<array<int, float|int>|null>|array<string, mixed>|null  $latlngStream  the latlng stream (a list, or {data: list})
     * @return array{track: ?list<array{0: float, 1: float}>, points: int, bounds: ?list<float>, source: ?string, shape: ?list<int>, shape_pts: ?int, shape_breaks: ?list<int>, shape_aspect: ?float, span_m: ?int}
     */
    public static function track(?array $latlngStream, ?string $polyline, int $budget = self::MAP_TRACK_POINTS): array
    {
        if (is_array($latlngStream) && ! array_is_list($latlngStream)) {
            $latlngStream = $latlngStream['data'] ?? null;
        }
        $latlng = null;
        $source = null;
        $fixes = array_values(array_filter(is_array($latlngStream) ? $latlngStream : [], static fn ($p) => is_array($p) && isset($p[0], $p[1])));
        if (count($fixes) > 1) {
            $latlng = array_map(static fn (array $p) => [(float) $p[0], (float) $p[1]], $fixes);
            $source = 'stream';
        }
        if ($latlng === null && $polyline) {
            $latlng = self::decodePolyline($polyline);
            $source = $latlng ? 'polyline' : null;
        }
        if (! $latlng) {
            return [
                'track' => null, 'points' => 0, 'bounds' => null, 'source' => null, 'shape' => null,
                'shape_pts' => null, 'shape_breaks' => null, 'shape_aspect' => null, 'span_m' => null,
            ];
        }
        $reduced = self::simplifyLatLng($latlng, $budget);
        $lats = array_column($reduced, 0);
        $lons = array_column($reduced, 1);
        $shape = ($source === 'stream' ? self::trace(null, self::TRACE_POINTS, $latlng) : self::trace($polyline)) ?? [];

        return [
            'track' => array_map(static fn (array $p) => [Num::round($p[0], 5), Num::round($p[1], 5)], $reduced),
            'points' => count($reduced),
            'bounds' => [Num::round(min($lons), 5), Num::round(min($lats), 5), Num::round(max($lons), 5), Num::round(max($lats), 5)],
            'source' => $source,
            'shape' => ($shape['trace'] ?? []) ?: null,
            'shape_pts' => $shape['trace_pts'] ?? null,
            'shape_breaks' => $shape['trace_breaks'] ?? [],
            'shape_aspect' => $shape['trace_aspect'] ?? null,
            'span_m' => $shape['trace_span_m'] ?? null,
        ];
    }
}
