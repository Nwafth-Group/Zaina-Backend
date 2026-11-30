<?php

namespace App\Service\Transport;

/**
 * Offline estimate: straight-line distance, stretched by a road factor, driven at an average city speed.
 * Swap the TravelTimeEstimator binding for a routing provider when real traffic times are needed.
 */
class HaversineTravelTimeEstimator implements TravelTimeEstimator
{
    private const EARTH_RADIUS_KM = 6371.0;

    public function minutesBetween(float $fromLat, float $fromLng, float $toLat, float $toLng): int
    {
        $kilometres = $this->distanceInKilometres($fromLat, $fromLng, $toLat, $toLng);
        if ($kilometres < 0.05) {
            return 0;
        }

        $speed = max(5.0, (float) config('transport.average_speed_kmh', 22));
        $factor = max(1.0, (float) config('transport.road_distance_factor', 1.4));

        return max(1, (int) ceil($kilometres * $factor / $speed * 60));
    }

    public function prepare(array $points): void {}

    public function distanceInKilometres(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $latDelta = deg2rad($toLat - $fromLat);
        $lngDelta = deg2rad($toLng - $fromLng);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($lngDelta / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }
}
