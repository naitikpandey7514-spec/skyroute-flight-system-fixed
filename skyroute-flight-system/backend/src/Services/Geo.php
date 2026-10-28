<?php
declare(strict_types=1);

namespace SkyRoute\Services;

final class Geo
{
    private const EARTH_RADIUS_KM = 6371.0;

    /** Great-circle (straight-line) distance in kilometres between two coordinates. */
    public static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return self::EARTH_RADIUS_KM * 2 * asin(min(1.0, sqrt($a)));
    }
}
