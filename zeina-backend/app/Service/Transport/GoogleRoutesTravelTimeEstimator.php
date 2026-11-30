<?php

namespace App\Service\Transport;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Real driving times from the Google Routes API (computeRouteMatrix).
 *
 * Times are cached per pair of places, so a pair is only paid for once per cache period.
 * Whenever Google cannot be reached or has no route, the straight-line estimate is used
 * instead, so planning never stops because of the provider.
 */
class GoogleRoutesTravelTimeEstimator implements TravelTimeEstimator
{
    private const ENDPOINT = 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix';

    /** Google allows 625 elements per request: 25 origins x 25 destinations. */
    private const MAX_SIDE = 25;

    /** @var array<string, int> */
    private array $memory = [];

    private bool $failureLogged = false;

    public function __construct(private HaversineTravelTimeEstimator $fallback) {}

    public function minutesBetween(float $fromLat, float $fromLng, float $toLat, float $toLng): int
    {
        $from = $this->point($fromLat, $fromLng);
        $to = $this->point($toLat, $toLng);
        if ($from === $to) {
            return 0;
        }

        $key = $this->key($from, $to);
        if (! isset($this->memory[$key])) {
            $cached = Cache::get($key);
            if ($cached === null) {
                $this->fetch([$from], [$to]);
            } else {
                $this->memory[$key] = (int) $cached;
            }
        }

        return $this->memory[$key] ?? $this->fallback->minutesBetween($fromLat, $fromLng, $toLat, $toLng);
    }

    public function prepare(array $points): void
    {
        $places = array_values(array_unique(array_map(fn (array $p): string => $this->point($p[0], $p[1]), $points)));
        if (count($places) < 2) {
            return;
        }

        $keys = [];
        foreach ($places as $from) {
            foreach ($places as $to) {
                if ($from !== $to && ! isset($this->memory[$this->key($from, $to)])) {
                    $keys[] = $this->key($from, $to);
                }
            }
        }
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach (Cache::many($chunk) as $key => $minutes) {
                if ($minutes !== null) {
                    $this->memory[$key] = (int) $minutes;
                }
            }
        }

        foreach (array_chunk($places, self::MAX_SIDE) as $origins) {
            foreach (array_chunk($places, self::MAX_SIDE) as $destinations) {
                if ($this->hasUnknownPair($origins, $destinations)) {
                    $this->fetch($origins, $destinations);
                }
            }
        }
    }

    /**
     * @param  array<int, string>  $origins
     * @param  array<int, string>  $destinations
     */
    private function hasUnknownPair(array $origins, array $destinations): bool
    {
        foreach ($origins as $from) {
            foreach ($destinations as $to) {
                if ($from !== $to && ! isset($this->memory[$this->key($from, $to)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $origins
     * @param  array<int, string>  $destinations
     */
    private function fetch(array $origins, array $destinations): void
    {
        $waypoint = function (string $place): array {
            [$lat, $lng] = explode(',', $place);

            return ['waypoint' => ['location' => ['latLng' => ['latitude' => (float) $lat, 'longitude' => (float) $lng]]]];
        };

        try {
            $response = Http::withHeaders([
                'X-Goog-Api-Key' => (string) config('transport.google_maps_server_key'),
                'X-Goog-FieldMask' => 'originIndex,destinationIndex,duration,condition',
            ])->timeout(15)->post(self::ENDPOINT, [
                'origins' => array_map($waypoint, $origins),
                'destinations' => array_map($waypoint, $destinations),
                'travelMode' => 'DRIVE',
                'routingPreference' => 'TRAFFIC_UNAWARE',
            ]);

            if (! $response->successful() || ! is_array($response->json())) {
                $this->logFailure('HTTP '.$response->status().' '.substr((string) $response->body(), 0, 300));

                return;
            }

            $factor = max(0.1, (float) config('transport.travel_time_factor', 1.0));
            $fresh = [];
            foreach ($response->json() as $element) {
                // Google leaves out fields that are zero, including index 0 and a duration of "0s".
                $from = $origins[$element['originIndex'] ?? 0] ?? null;
                $to = $destinations[$element['destinationIndex'] ?? 0] ?? null;
                if ($from === null || $to === null || $from === $to || ($element['condition'] ?? '') !== 'ROUTE_EXISTS') {
                    continue;
                }

                $seconds = (int) rtrim((string) ($element['duration'] ?? '0s'), 's');
                $fresh[$this->key($from, $to)] = max(1, (int) ceil($seconds / 60 * $factor));
            }

            if ($fresh !== []) {
                $this->memory = $fresh + $this->memory;
                Cache::putMany($fresh, now()->addDays(max(1, (int) config('transport.travel_cache_days', 30))));
            }
        } catch (Throwable $exception) {
            $this->logFailure($exception->getMessage());
        }
    }

    private function logFailure(string $reason): void
    {
        if (! $this->failureLogged) {
            $this->failureLogged = true;
            Log::warning('Transport: Google Routes travel times unavailable, using the straight-line estimate. '.$reason);
        }
    }

    /**
     * Places are rounded to about 11 metres, so the same address always hits the same cache entry.
     */
    private function point(float $lat, float $lng): string
    {
        return sprintf('%.4f,%.4f', $lat, $lng);
    }

    private function key(string $from, string $to): string
    {
        return 'transport:drive:'.$from.'>'.$to;
    }
}
