<?php
declare(strict_types=1);

namespace App;

final class Geo
{
    private const EARTH_RADIUS_M = 6371008.8;

    public static function haversineMeters(
        float $lat1,
        float $lon1,
        float $lat2,
        float $lon2
    ): float {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $deltaPhi = deg2rad($lat2 - $lat1);
        $deltaLambda = deg2rad($lon2 - $lon1);

        $a = sin($deltaPhi / 2) ** 2
            + cos($phi1) * cos($phi2) * sin($deltaLambda / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }

    /**
     * @param array{0: float, 1: float} $coord1 [lon, lat]
     * @param array{0: float, 1: float} $coord2 [lon, lat]
     */
    public static function haversineMetersForCoords(array $coord1, array $coord2): float
    {
        return self::haversineMeters($coord1[1], $coord1[0], $coord2[1], $coord2[0]);
    }

    /**
     * @param list<array{0: float, 1: float}> $coords [lon, lat]
     */
    public static function distanceKmFromCoords(array $coords): float
    {
        if (count($coords) < 2) {
            return 0.0;
        }

        $meters = 0.0;
        $last = $coords[0];
        for ($i = 1, $count = count($coords); $i < $count; $i++) {
            $current = $coords[$i];
            $meters += self::haversineMetersForCoords($last, $current);
            $last = $current;
        }

        return $meters / 1000.0;
    }

    /**
     * @param list<float> $values
     */
    public static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        $middle = intdiv($count, 2);
        if ($count % 2 === 1) {
            return (float) $values[$middle];
        }

        return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2.0;
    }
}
