<?php

declare(strict_types=1);

namespace Database\Seeders;

use InvalidArgumentException;

/**
 * One closed ring with distances along it, and its altitude: one level for the whole ring (a lake
 * shore) or one altitude per vertex, interpolated along each edge like the position.
 */
final class DemoRoute
{
    /** @var list<array{0: float, 1: float}> */
    public readonly array $ring;

    /** @var list<float> cumulative metres at each vertex (first 0, last = the closing edge's start) */
    private array $at = [];

    public readonly float $length;

    /** @var list<float> metres above sea level at each vertex */
    private array $altitudes;

    /**
     * @param  list<array{0: float, 1: float}>  $ring
     * @param  float|list<float>  $altitude  one level for the whole ring, or one per vertex
     */
    public function __construct(array $ring, float|array $altitude)
    {
        $this->ring = array_values($ring);
        $n = count($this->ring);
        $this->altitudes = is_array($altitude) ? array_map('floatval', array_values($altitude)) : array_fill(0, $n, $altitude);
        if (count($this->altitudes) !== $n) {
            throw new InvalidArgumentException('a route needs one altitude per vertex');
        }
        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $this->at[] = $sum;
            $sum += self::metres($this->ring[$i], $this->ring[($i + 1) % $n]);
        }
        $this->length = $sum;
    }

    /** Great-circle distance in metres (haversine). */
    public static function metres(array $a, array $b): float
    {
        $r = 6371008.8;
        $p1 = deg2rad($a[0]);
        $p2 = deg2rad($b[0]);
        $dp = $p2 - $p1;
        $dl = deg2rad($b[1] - $a[1]);
        $h = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    /**
     * The point $metres along the ring from vertex 0 (wrapping), as [lat, lon].
     *
     * @return array{0: float, 1: float}
     */
    public function at(float $metres): array
    {
        [$a, $b, $f] = $this->edge($metres);

        return [$this->ring[$a][0] + ($this->ring[$b][0] - $this->ring[$a][0]) * $f, $this->ring[$a][1] + ($this->ring[$b][1] - $this->ring[$a][1]) * $f];
    }

    /** The altitude (metres above sea level) $metres along the ring from vertex 0 (wrapping). */
    public function altitudeAt(float $metres): float
    {
        [$a, $b, $f] = $this->edge($metres);

        return $this->altitudes[$a] + ($this->altitudes[$b] - $this->altitudes[$a]) * $f;
    }

    /**
     * The edge $metres along the ring falls on: its two vertices and the fraction along it.
     *
     * @return array{0: int, 1: int, 2: float}
     */
    private function edge(float $metres): array
    {
        $d = fmod($metres, $this->length);
        if ($d < 0) {
            $d += $this->length;
        }
        $n = count($this->ring);
        // binary search for the edge
        $lo = 0;
        $hi = $n - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->at[$mid] <= $d) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $edge = (($lo + 1 < $n) ? $this->at[$lo + 1] : $this->length) - $this->at[$lo];

        return [$lo, ($lo + 1) % $n, $edge > 0 ? ($d - $this->at[$lo]) / $edge : 0.0];
    }
}
