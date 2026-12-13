<?php

namespace App\Service\Transport;

/**
 * Builds one day route per vehicle with a cheapest-insertion heuristic for
 * pickups and drop-offs with time windows, seat capacity and ride-time limits.
 *
 * All times are minutes from midnight. The planner is pure: it reads no models
 * and writes nothing, so a plan for the same input is always the same.
 */
class RoutePlanner
{
    public const PICKUP = 'P';

    public const DROPOFF = 'D';

    private const WAIT_WEIGHT = 0.5;

    private const OVER_TARGET_WAIT_WEIGHT = 1.0;

    private const RIDE_WEIGHT = 0.05;

    /** A bus should not sit parked outside a customer address long before dropoff opens. */
    private const MAX_CUSTOMER_DROPOFF_WAIT = 20;

    /** Requests whose pickups open within the same half hour leave "at the same time". */
    private const WAVE_MINUTES = 30;

    /** @var array<string, array{lat: float, lng: float}> */
    private array $locations = [];

    /** @var array<string, int> */
    private array $travelCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $requests = [];

    private string $depot = TransportLegBuilder::DEPOT_KEY;

    /** @var array<int, array{depot: string, zone: int|null}> where each bus starts from and the zone it may work in */
    private array $vehicleMeta = [];

    private bool $balancing = true;

    private int $minPassengers = 0;

    private float $lowLoadPenalty = 0.0;

    private int $dwell = 0;

    private int $targetWait = 15;

    private int $seed = 1;

    private bool $separateGenders = false;

    private ?int $maxIterations = null;

    public function __construct(private TravelTimeEstimator $travel) {}

    /**
     * @param  array<int, array<string, mixed>>  $requests  id, qty, origin, destination, pickup_earliest, pickup_latest,
     *                                                      dropoff_earliest, dropoff_latest, max_ride, locked (optional)
     * @param  array<int, array{id: int, capacity: int, depot?: string, zone?: int|null}>  $vehicles
     * @param  array<string, array<string, mixed>>  $locations  key => lat, lng
     * @param  array<int, array<int, array<string, mixed>>>  $seeds  vehicle id => locked nodes in driving order
     * @param  int|null  $maxIterations  cap on improvement rounds, for quick answers
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<int, string>}
     */
    public function plan(array $requests, array $vehicles, array $locations, array $seeds = [], ?int $maxIterations = null): array
    {
        $this->prepare($requests, $locations);
        $this->maxIterations = $maxIterations;

        $routes = [];
        $this->vehicleMeta = [];
        foreach ($vehicles as $vehicle) {
            $this->remember($vehicle);
            $nodes = $seeds[$vehicle['id']] ?? [];
            $evaluation = $this->evaluate($nodes, $vehicle['capacity'], $vehicle['id']) ?? $this->evaluate([], $vehicle['capacity'], $vehicle['id']);
            $routes[$vehicle['id']] = ['capacity' => $vehicle['capacity']] + $evaluation;
        }

        $queue = array_values(array_filter($requests, fn (array $r): bool => empty($r['locked'])));
        // Workers a dispatcher placed by hand are seated first, everybody else is planned around them.
        // Among those leaving around the same time, teams get their seats before single workers.
        $rank = fn (array $r): array => [empty($r['vehicle_id']), intdiv($r['pickup_earliest'], self::WAVE_MINUTES), empty($r['team']), $r['pickup_earliest'], $r['dropoff_latest'], $r['id']];
        usort($queue, fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        $solution = $this->insertAll($queue, ['routes' => $routes, 'unserved' => []]);
        $solution = $this->improve($solution, $queue);
        $solution = $this->dropIncompleteBundles($solution, $requests);

        return ['routes' => $solution['routes'], 'unserved' => array_keys($solution['unserved'])];
    }

    /**
     * @param  array<int, array<string, mixed>>  $queue
     * @param  array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}  $solution
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}
     */
    private function insertAll(array $queue, array $solution): array
    {
        foreach ($queue as $request) {
            $best = $this->cheapestInsertion($request, $solution['routes']);

            if ($best === null) {
                $solution['unserved'][$request['id']] = $request['qty'];

                continue;
            }

            unset($solution['unserved'][$request['id']]);
            $solution['routes'][$best['vehicle_id']] = ['capacity' => $solution['routes'][$best['vehicle_id']]['capacity']] + $best['evaluation'];
        }

        return $solution;
    }

    /**
     * Large neighbourhood search: repeatedly take some workers off the buses and seat them again
     * in another order, keeping the result whenever it serves more workers or drives less.
     * The random sequence is seeded from the input, so the same day always gives the same plan.
     *
     * @param  array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}  $best
     * @param  array<int, array<string, mixed>>  $queue
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}
     */
    private function improve(array $best, array $queue): array
    {
        $count = count($queue);
        // Bigger days cost more per round, so they get fewer rounds and planning time stays bounded.
        $iterations = min($this->maxIterations ?? PHP_INT_MAX, (int) config('transport.improvement_iterations', 200), max(25, intdiv(2400, max(1, $count))));
        if ($count < 3 || $iterations < 1) {
            return $best;
        }

        $this->seed = crc32(implode(',', array_column($queue, 'id'))) ?: 1;
        $bestScore = $this->score($best);
        $sinceImprovement = 0;

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            // Stop once more rounds stopped paying off; a day that cannot be fully served gives up sooner.
            if ($sinceImprovement >= ($best['unserved'] === [] ? 60 : 40)) {
                break;
            }

            $size = min($count, max(2, (int) ceil($count * (0.1 + 0.25 * $this->random()))));
            $removed = $iteration % 2 === 0
                ? $this->pickRandom($queue, $size)
                : $this->pickSameWave($queue, $size);
            foreach ($queue as $request) {
                if (isset($best['unserved'][$request['id']])) {
                    $removed[$request['id']] = $request;
                }
            }

            $bundles = array_filter(array_column($removed, 'bundle', 'bundle'));
            foreach ($queue as $request) {
                if (isset($request['bundle'], $bundles[$request['bundle']])) {
                    $removed[$request['id']] = $request;
                }
            }

            $candidate = $this->without($best, $removed);
            if ($candidate === null) {
                continue;
            }

            $order = array_values($removed);
            $this->shuffle($order);
            $candidate = $this->insertAll($order, $candidate);
            $score = $this->score($candidate);

            if ($score < $bestScore) {
                $best = $candidate;
                $bestScore = $score;
                $sinceImprovement = 0;
            } else {
                $sinceImprovement++;
            }
        }

        return $best;
    }

    /**
     * Unserved seats first, driving and waiting cost second.
     *
     * @param  array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}  $solution
     * @return array{0: int, 1: float}
     */
    private function score(array $solution): array
    {
        return [array_sum($solution['unserved']), round(array_sum(array_column($solution['routes'], 'cost')), 4)];
    }

    /**
     * @param  array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}  $solution
     * @param  array<string, array<string, mixed>>  $removed
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}|null
     */
    private function without(array $solution, array $removed): ?array
    {
        foreach ($solution['routes'] as $vehicleId => $route) {
            $nodes = array_values(array_filter($route['nodes'], fn (array $n): bool => ! isset($removed[$n['request']])));
            if (count($nodes) === count($route['nodes'])) {
                continue;
            }

            $evaluation = $this->evaluate($nodes, $route['capacity'], $vehicleId);
            if ($evaluation === null) {
                return null;
            }
            $solution['routes'][$vehicleId] = ['capacity' => $route['capacity']] + $evaluation;
        }

        foreach ($removed as $id => $request) {
            $solution['unserved'][$id] = $request['qty'];
        }

        return $solution;
    }

    /**
     * @param  array<int, array<string, mixed>>  $queue
     * @return array<string, array<string, mixed>>
     */
    private function pickRandom(array $queue, int $size): array
    {
        $this->shuffle($queue);
        $picked = [];
        foreach (array_slice($queue, 0, $size) as $request) {
            $picked[$request['id']] = $request;
        }

        return $picked;
    }

    /**
     * Requests that travel around the same time compete for the same buses.
     *
     * @param  array<int, array<string, mixed>>  $queue
     * @return array<string, array<string, mixed>>
     */
    private function pickSameWave(array $queue, int $size): array
    {
        $anchor = $queue[(int) floor($this->random() * count($queue))]['pickup_earliest'];
        usort($queue, fn (array $a, array $b): int => [abs($a['pickup_earliest'] - $anchor), $a['id']]
            <=> [abs($b['pickup_earliest'] - $anchor), $b['id']]);

        $picked = [];
        foreach (array_slice($queue, 0, $size) as $request) {
            $picked[$request['id']] = $request;
        }

        return $picked;
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function shuffle(array &$items): void
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = (int) floor($this->random() * ($i + 1));
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
    }

    /**
     * Deterministic pseudo-random number in [0, 1).
     */
    private function random(): float
    {
        $this->seed = ($this->seed * 1103515245 + 12345) & 0x7FFFFFFF;

        return $this->seed / 0x80000000;
    }

    /**
     * The vehicle already carrying members of this team, if any.
     *
     * @param  array<int, array<string, mixed>>  $routes
     */
    private function vehicleOfBundle(?string $bundle, array $routes): ?int
    {
        if ($bundle === null) {
            return null;
        }

        foreach ($routes as $vehicleId => $route) {
            foreach ($route['nodes'] as $node) {
                if ($node['bundle'] === $bundle) {
                    return $vehicleId;
                }
            }
        }

        return null;
    }

    /**
     * A team either travels complete or not at all: when one member found no seat,
     * the others are taken off as well so the whole team shows up as needing transport.
     * Teams with a trip already published to a driver are left alone.
     *
     * @param  array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}  $solution
     * @param  array<int, array<string, mixed>>  $requests
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<string, int>}
     */
    private function dropIncompleteBundles(array $solution, array $requests): array
    {
        $incomplete = [];
        $published = [];
        foreach ($requests as $request) {
            if (! isset($request['bundle'])) {
                continue;
            }
            if (! empty($request['locked'])) {
                $published[$request['bundle']] = true;
            } elseif (isset($solution['unserved'][$request['id']])) {
                $incomplete[$request['bundle']] = true;
            }
        }

        $removed = [];
        foreach ($requests as $request) {
            if (isset($request['bundle'], $incomplete[$request['bundle']])
                && ! isset($published[$request['bundle']])
                && ! isset($solution['unserved'][$request['id']])) {
                $removed[$request['id']] = $request;
            }
        }

        return $removed === [] ? $solution : ($this->without($solution, $removed) ?? $solution);
    }

    /**
     * Whether a seed route is still drivable as published.
     *
     * @param  array<int, array<string, mixed>>  $requests
     * @param  array<string, array<string, mixed>>  $locations
     * @param  array<int, array<string, mixed>>  $nodes
     */
    public function isFeasible(array $requests, array $locations, array $nodes, array $vehicle): bool
    {
        $this->prepare($requests, $locations);
        $this->remember($vehicle);

        return $this->evaluate($nodes, $vehicle['capacity'], $vehicle['id']) !== null;
    }

    /**
     * @param  array{id: int, capacity: int, depot?: string, zone?: int|null}  $vehicle
     */
    private function remember(array $vehicle): void
    {
        $this->vehicleMeta[$vehicle['id']] = [
            'depot' => $vehicle['depot'] ?? TransportLegBuilder::DEPOT_KEY,
            'zone' => $vehicle['zone'] ?? null,
        ];
    }

    /**
     * Whether buses are filled evenly (runs below the minimum number of passengers are avoided).
     */
    public function balanceLoads(bool $balance): void
    {
        $this->balancing = $balance;
    }

    /**
     * Checks whether an unserved request could fit on the planned routes if gender separation were off.
     *
     * @param  array<string, mixed>  $request
     * @param  array<int, array<string, mixed>>  $routes
     * @param  array<string, array<string, mixed>>  $locations
     * @param  array<int, array<string, mixed>>  $vehicles
     */
    public function wouldFitWithoutGenderRule(array $request, array $routes, array $locations, array $vehicles): bool
    {
        if (! (bool) config('transport.separate_genders', true) || $routes === []) {
            return false;
        }

        $this->locations = $locations;
        $this->requests[$request['id']] = $request;
        foreach ($vehicles as $vehicle) {
            $this->remember($vehicle);
        }

        $prev = $this->separateGenders;
        $this->separateGenders = false;
        try {
            return $this->cheapestInsertion($request, $routes) !== null;
        } finally {
            $this->separateGenders = $prev;
        }
    }

    public function travelMinutes(string $from, string $to): int
    {
        if ($from === $to) {
            return 0;
        }

        $key = $from.'|'.$to;
        if (! isset($this->travelCache[$key])) {
            $this->travelCache[$key] = $this->travel->minutesBetween(
                $this->locations[$from]['lat'],
                $this->locations[$from]['lng'],
                $this->locations[$to]['lat'],
                $this->locations[$to]['lng'],
            ) + $this->dwell;
        }

        return $this->travelCache[$key];
    }

    /**
     * @return array<string, mixed>
     */
    public static function node(array $request, string $kind, ?int $pinnedTime = null, ?int $maxSlip = null): array
    {
        $isPickup = $kind === self::PICKUP;
        $earliest = $isPickup ? $request['pickup_earliest'] : $request['dropoff_earliest'];
        $latest = $isPickup ? $request['pickup_latest'] : $request['dropoff_latest'];
        if ($pinnedTime !== null) {
            $latest = max($latest, $pinnedTime);
            // A published time that may barely move: later insertions have to fit around it.
            if ($maxSlip !== null) {
                $latest = min($latest, $pinnedTime + $maxSlip);
            }
        }

        return [
            'request' => $request['id'],
            'kind' => $kind,
            'location' => $isPickup ? $request['origin'] : $request['destination'],
            'earliest' => $pinnedTime ?? $earliest,
            'latest' => $latest,
            'window_start' => $earliest,
            'qty' => $isPickup ? $request['qty'] : -$request['qty'],
            'pinned' => $pinnedTime !== null,
            'any_zone' => $pinnedTime !== null || ! empty($request['vehicle_id']),
            'waits' => $isPickup && ! empty($request['penalise_wait']),
            'gender' => $request['gender'] ?? null,
            'bundle' => ($request['bundle_anchor'] ?? null) === $kind ? ($request['bundle'] ?? null) : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     * @param  array<string, array<string, mixed>>  $locations
     */
    private function prepare(array $requests, array $locations): void
    {
        $this->locations = $locations;
        $this->travelCache = [];
        $this->requests = [];
        foreach ($requests as $request) {
            $this->requests[$request['id']] = $request;
        }
        $this->dwell = (int) config('transport.stop_service_minutes', 3);
        $this->targetWait = (int) config('transport.target_wait_minutes', 15);
        $this->separateGenders = (bool) config('transport.separate_genders', true);
        $this->minPassengers = $this->balancing ? (int) config('transport.min_passengers', 4) : 0;
        $this->lowLoadPenalty = (float) config('transport.low_occupancy_penalty_minutes', 10);
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<int, array<string, mixed>>  $routes
     * @return array{vehicle_id: int, evaluation: array<string, mixed>}|null
     */
    private function cheapestInsertion(array $request, array $routes): ?array
    {
        $pickup = self::node($request, self::PICKUP);
        $dropoff = self::node($request, self::DROPOFF);
        $best = null;
        $bestDelta = INF;
        // A dispatcher's choice of bus comes first; otherwise a team follows its members.
        $teamVehicle = $request['vehicle_id'] ?? $this->vehicleOfBundle($request['bundle'] ?? null, $routes);

        foreach ($routes as $vehicleId => $route) {
            if ($request['qty'] > $route['capacity'] || ($teamVehicle !== null && $teamVehicle !== $vehicleId)) {
                continue;
            }

            $nodes = $route['nodes'];
            $begin = $route['begin'];
            $count = count($nodes);

            for ($i = 0; $i <= $count; $i++) {
                if ($i > 0 && $begin[$i - 1] > $pickup['latest']) {
                    break;
                }
                if ($i < $count && $nodes[$i]['latest'] < $pickup['earliest']) {
                    continue;
                }

                for ($j = $i; $j <= $count; $j++) {
                    if ($j > $i && $begin[$j - 1] > $dropoff['latest']) {
                        break;
                    }
                    if ($j < $count && $nodes[$j]['latest'] < $dropoff['earliest']) {
                        continue;
                    }

                    $candidate = array_merge(
                        array_slice($nodes, 0, $i),
                        [$pickup],
                        array_slice($nodes, $i, $j - $i),
                        [$dropoff],
                        array_slice($nodes, $j),
                    );

                    $evaluation = $this->evaluate($candidate, $route['capacity'], $vehicleId);
                    if ($evaluation === null) {
                        continue;
                    }

                    $delta = $evaluation['cost'] - $route['cost'];
                    if ($delta < $bestDelta - 1e-9) {
                        $bestDelta = $delta;
                        $best = ['vehicle_id' => $vehicleId, 'evaluation' => $evaluation];
                    }
                }
            }
        }

        return $best;
    }

    /**
     * Simulates a route. Returns null when a window, the capacity or a ride limit is broken.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array{nodes: array<int, array<string, mixed>>, arrival: array<int, int>, begin: array<int, int>, cost: float, drive: int}|null
     */
    private function evaluate(array $nodes, int $capacity, ?int $vehicleId = null): ?array
    {
        $depot = $this->vehicleMeta[$vehicleId]['depot'] ?? $this->depot;
        $zone = $this->vehicleMeta[$vehicleId]['zone'] ?? null;
        $nodes = $this->dropoffsFirstAtSameStop($nodes);
        $count = count($nodes);
        $arrival = [];
        $begin = [];
        $drive = 0;
        $load = 0;
        $clock = 0;
        $position = $depot;
        $aboard = ['male' => 0, 'female' => 0];
        $peak = 0;
        $lowLoad = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $node = $nodes[$i];
            $minutes = $this->travelMinutes($position, $node['location']);
            $drive += $minutes;
            $arrival[$i] = $clock + $minutes;
            $begin[$i] = max($arrival[$i], $node['earliest']);

            if ($begin[$i] > $node['latest']) {
                return null;
            }

            $load += $node['qty'];
            if ($load > $capacity) {
                return null;
            }

            // A bus stays in its zone, unless a dispatcher placed these workers on it by hand.
            if ($zone !== null && empty($node['any_zone'])) {
                $stopZone = $this->locations[$node['location']]['zone'] ?? null;
                if ($stopZone !== null && $stopZone !== $zone) {
                    return null;
                }
            }

            // Men and women never share the bus: one group must be off before the other boards.
            if ($this->separateGenders && isset($aboard[$node['gender']])) {
                $aboard[$node['gender']] += $node['qty'];
                if ($aboard['male'] > 0 && $aboard['female'] > 0) {
                    return null;
                }
            }

            // A run that never carries the minimum number of passengers is a poorly used bus: its
            // passengers are better spread so every bus that goes out is worth sending.
            $peak = max($peak, $load);
            if ($load === 0 && $peak > 0) {
                $lowLoad += $this->lowLoadPenalty * max(0, $this->minPassengers - $peak);
                $peak = 0;
            }

            $clock = $begin[$i];
            $position = $node['location'];
        }

        $drive += $this->travelMinutes($position, $depot);
        $begin = $this->boardAsLateAsPossible($nodes, $begin);

        for ($i = 1; $i < $count; $i++) {
            $node = $nodes[$i];
            if (! $node['pinned']
                && $node['kind'] === self::DROPOFF
                && str_starts_with($node['location'], 'addr:')) {
                $actualArrival = $begin[$i - 1] + $this->travelMinutes($nodes[$i - 1]['location'], $node['location']);
                if (($begin[$i] - $actualArrival) > self::MAX_CUSTOMER_DROPOFF_WAIT) {
                    return null;
                }
            }
        }

        $cost = $drive + $lowLoad;
        $pickedAt = [];
        $teamAt = [];
        for ($i = 0; $i < $count; $i++) {
            $node = $nodes[$i];
            $quantity = abs($node['qty']);

            // A team travels together: its members get on (or off) at the same stop at the same moment.
            if ($node['bundle'] !== null) {
                if (isset($teamAt[$node['bundle']]) && $teamAt[$node['bundle']] !== $begin[$i]) {
                    return null;
                }
                $teamAt[$node['bundle']] = $begin[$i];
            }

            if ($node['kind'] === self::PICKUP) {
                $pickedAt[$node['request']] = $begin[$i];

                if ($node['waits'] && ! $node['pinned']) {
                    $wait = $begin[$i] - $node['window_start'];
                    $cost += self::WAIT_WEIGHT * $wait * $quantity;
                    $cost += self::OVER_TARGET_WAIT_WEIGHT * max(0, $wait - $this->targetWait) * $quantity;
                }

                continue;
            }

            if (! isset($pickedAt[$node['request']])) {
                return null;
            }

            $ride = $begin[$i] - $pickedAt[$node['request']];
            if ($ride > ($this->requests[$node['request']]['max_ride'] ?? PHP_INT_MAX)) {
                return null;
            }
            $cost += self::RIDE_WEIGHT * $ride * $quantity;
        }

        return ['nodes' => $nodes, 'arrival' => $arrival, 'begin' => $begin, 'cost' => $cost, 'drive' => $drive];
    }

    /**
     * At one physical stop passengers get off before others board, so seats free up first.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function dropoffsFirstAtSameStop(array $nodes): array
    {
        $ordered = [];
        $count = count($nodes);
        $i = 0;

        while ($i < $count) {
            $j = $i;
            $dropoffs = [];
            $pickups = [];
            while ($j < $count && $nodes[$j]['location'] === $nodes[$i]['location']) {
                if ($nodes[$j]['kind'] === self::DROPOFF) {
                    $dropoffs[] = $nodes[$j];
                } else {
                    $pickups[] = $nodes[$j];
                }
                $j++;
            }
            array_push($ordered, ...$dropoffs, ...$pickups);
            $i = $j;
        }

        return $ordered;
    }

    /**
     * Workers going to a customer board when the bus really has to leave their gathering point,
     * not when it happens to be free: each such pickup is pushed as late as the next stop allows.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, int>  $begin
     * @return array<int, int>
     */
    private function boardAsLateAsPossible(array $nodes, array $begin): array
    {
        for ($k = count($nodes) - 2; $k >= 0; $k--) {
            $node = $nodes[$k];
            if ($node['kind'] !== self::PICKUP || $node['pinned'] || $node['waits']) {
                continue;
            }

            $leaveBy = $begin[$k + 1] - $this->travelMinutes($node['location'], $nodes[$k + 1]['location']);
            $begin[$k] = max($begin[$k], min($node['latest'], $leaveBy));
        }

        return $begin;
    }
}
