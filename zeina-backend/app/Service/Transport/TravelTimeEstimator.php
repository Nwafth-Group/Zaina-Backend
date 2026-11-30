<?php

namespace App\Service\Transport;

interface TravelTimeEstimator
{
    /**
     * Estimated driving time in whole minutes between two coordinates.
     */
    public function minutesBetween(float $fromLat, float $fromLng, float $toLat, float $toLng): int;

    /**
     * Called once with every place of a day before planning, so a provider can fetch
     * all travel times in a few requests instead of one per pair.
     *
     * @param  array<int, array{0: float, 1: float}>  $points  [latitude, longitude]
     */
    public function prepare(array $points): void;
}
