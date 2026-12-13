<?php

namespace App\Service\Transport;

use App\Models\CustomerAddress;
use App\Models\DeparturePoint;
use App\Models\Service;
use App\Models\ServiceZone;
use App\Models\TransportLeg;
use App\Models\TransportLegOverride;
use App\Models\TransportPlan;
use App\Models\TransportSetting;
use App\Models\TransportTrip;
use App\Models\TransportTripStop;
use App\Models\Vehicle;
use App\Models\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Plans the buses of one service date and stores the result.
 *
 * Planning is idempotent: it can run after every booking change and from the
 * scheduler. Legs that are about to start keep their vehicle and order, so a
 * plan that was already communicated to a driver only changes when it has to.
 */
class TransportPlanService
{
    /** Nodes at one address within this many minutes are a single stop. */
    private const SAME_STOP_MINUTES = 20;

    /** Id given to a booking that is only being tested, never stored. */
    private const CANDIDATE_BOOKING_ID = -1;

    /** Lock horizon that keeps every planned leg of the day in place. */
    private const KEEP_EVERYTHING = 1440;

    /** @var array<int, array{id: int, capacity: int, depot: string, zone: int|null}> the buses of the day being planned */
    private array $vehicleSpecs = [];

    public function __construct(
        private TransportLegBuilder $legBuilder,
        private RoutePlanner $planner,
    ) {}

    public function planDate(string $date, ?Carbon $now = null): TransportPlan
    {
        $date = Carbon::parse($date)->toDateString();
        $now = ($now ?? Carbon::now())->copy();

        return Cache::lock('transport-plan:'.$date, 120)->block(30, function () use ($date, $now): TransportPlan {
            return $this->buildAndStore($date, $now);
        });
    }

    private function buildAndStore(string $date, Carbon $now): TransportPlan
    {
        $today = $now->toDateString();
        $existingPlan = TransportPlan::whereDate('service_date', $date)->first();

        // The past is history: never rewrite a day that is already over.
        if ($date < $today && $existingPlan) {
            return $existingPlan;
        }

        $draft = $this->draft($date, $now);
        [$built, $requests, $legRequest, $tooLate, $result] = $draft['best'];
        $vehicles = $draft['vehicles'];
        $issues = array_merge($draft['issues'], $built['issues'], $this->zonesWithoutVehicle($built['locations'], $vehicles));
        $isToday = $draft['is_today'];
        $nowMinutes = $draft['now_minutes'];
        $freezeUntil = $draft['freeze_until'];

        return DB::transaction(function () use ($date, $now, $isToday, $nowMinutes, $freezeUntil, $built, $issues, $vehicles, $requests, $legRequest, $tooLate, $result): TransportPlan {
            return $this->store($date, $now, $isToday, $nowMinutes, $freezeUntil, $built, $issues, $vehicles, $requests, $legRequest, $tooLate, $result);
        });
    }

    /**
     * Whether the buses could take the workers of a booking that does not exist yet, to and from
     * the customer, without leaving anybody else behind. Nothing is stored.
     *
     * Always true while transport is not set up (no depot or no active vehicle), so bookings are
     * never blocked by a missing configuration.
     *
     * @param  iterable<int, Worker>  $workers
     */
    public function canTransport(string $date, string $startTime, string $endTime, CustomerAddress $address, iterable $workers, ?Service $service = null, bool $isTeam = false, ?Carbon $now = null): bool
    {
        $date = Carbon::parse($date)->toDateString();
        $now = ($now ?? Carbon::now())->copy();
        $workers = collect($workers)->values();
        if ($workers->isEmpty() || $address->latitude === null || $address->longitude === null) {
            return true;
        }
        $workers->each(fn (Worker $worker) => $worker->loadMissing('departurePoint'));
        $service?->loadMissing('schedules');

        $candidate = [
            'id' => self::CANDIDATE_BOOKING_ID,
            'reference' => 'NEW',
            'start' => $this->toMinutes($startTime),
            'end' => $this->toMinutes($endTime),
            'address' => $address,
            'workers' => $workers,
            'service' => $service,
            'started' => false,
            'team' => $isTeam,
        ];

        $draft = $this->draft($date, $now, [$candidate]);
        if ($draft['issues'] !== []) {
            return true;
        }

        $leftBehind = 0;
        foreach ($this->unservedLegs($draft['best']) as $leg) {
            if ($leg['to_booking_id'] === self::CANDIDATE_BOOKING_ID || $leg['from_booking_id'] === self::CANDIDATE_BOOKING_ID) {
                return false;
            }
            $leftBehind++;
        }

        if ($leftBehind === 0) {
            return true;
        }

        // Other workers are without a bus: only acceptable if they already were before this booking.
        $existing = TransportPlan::whereDate('service_date', $date)->first();
        $before = $existing
            ? (int) ($existing->stats['legs_unserved'] ?? 0)
            : count($this->unservedLegs($this->draft($date, $now)['best']));

        return $leftBehind <= $before;
    }

    /**
     * What would happen if a dispatcher placed these legs by hand: the day is planned in memory with and
     * without the change, and the change is only acceptable when nobody else loses their bus.
     *
     * A leg of a team stands for the whole team, so the decision is applied to all its members.
     *
     * @param  array<int, string>  $legKeys
     * @return array{ok: bool, reason: ?string, leg_keys: array<int, string>, legs: array<int, array<string, mixed>>, newly_unserved: array<int, string>}
     */
    public function previewManualChange(string $date, array $legKeys, string $mode, ?int $vehicleId, int $allowMinutes, ?Carbon $now = null): array
    {
        $date = Carbon::parse($date)->toDateString();
        $now = ($now ?? Carbon::now())->copy();
        $stored = $this->storedOverrides($date);

        $legs = TransportLeg::whereDate('service_date', $date)->get()->keyBy('leg_key');
        $targets = [];
        foreach ($legKeys as $key) {
            $leg = $legs->get($key);
            if (! $leg) {
                return ['ok' => false, 'reason' => 'leg_not_found', 'leg_keys' => [], 'legs' => [], 'newly_unserved' => []];
            }
            $targets[$key] = true;
            if ($this->isTeamLeg($date, $key)) {
                foreach ($legs as $mate) {
                    if ($mate->type === $leg->type && $mate->from_booking_id === $leg->from_booking_id && $mate->to_booking_id === $leg->to_booking_id) {
                        $targets[$mate->leg_key] = true;
                    }
                }
            }
        }

        $change = $stored;
        foreach (array_keys($targets) as $key) {
            $change[$key] = ['mode' => $mode, 'vehicle_id' => $vehicleId, 'allow_minutes' => $allowMinutes];
        }
        // Everybody else stays exactly where the stored plan has them; only the chosen legs move.
        $after = $this->draft($date, $now, [], $change, keepEverything: true);

        $missingBefore = $legs->where('status', 'unserved')->keys()->all();
        $missingAfter = array_column($this->unservedLegs($after['best']), 'key');
        $newlyUnserved = array_values(array_diff($missingAfter, $missingBefore, array_keys($targets)));

        $times = $this->plannedTimes($after['best']);
        $details = [];
        $allSeated = true;
        foreach (array_keys($targets) as $key) {
            $seated = $mode === TransportLegOverride::MODE_EXTERNAL || isset($times[$key]);
            $allSeated = $allSeated && $seated;
            $details[] = [
                'leg_key' => $key,
                'worker_id' => $legs[$key]->worker_id,
                'type' => $legs[$key]->type,
                'planned_pickup_time' => isset($times[$key]) ? substr($this->toTime($times[$key][0]), 0, 5) : null,
                'planned_dropoff_time' => isset($times[$key]) ? substr($this->toTime($times[$key][1]), 0, 5) : null,
            ];
        }

        $reason = match (true) {
            ! $allSeated => $this->manualFitFailureReason($targets, $times, $mode, $vehicleId, $after),
            $newlyUnserved !== [] => 'others_lose_transport',
            default => null,
        };

        return [
            'ok' => $reason === null,
            'reason' => $reason,
            'leg_keys' => array_keys($targets),
            'legs' => $details,
            'newly_unserved' => $newlyUnserved,
        ];
    }

    /**
     * Stores a manual decision and replans. Refused when the preview is not clean.
     *
     * @param  array<int, string>  $legKeys
     * @return array<string, mixed> the preview the decision was based on
     */
    public function applyManualChange(string $date, array $legKeys, string $mode, ?int $vehicleId, int $allowMinutes, ?string $note = null, ?int $userId = null): array
    {
        $date = Carbon::parse($date)->toDateString();
        $preview = $this->previewManualChange($date, $legKeys, $mode, $vehicleId, $allowMinutes);
        if (! $preview['ok']) {
            return $preview;
        }

        foreach ($preview['leg_keys'] as $key) {
            TransportLegOverride::updateOrCreate(
                ['service_date' => $date, 'leg_key' => $key],
                ['mode' => $mode, 'vehicle_id' => $mode === TransportLegOverride::MODE_VEHICLE ? $vehicleId : null, 'allow_minutes' => $allowMinutes, 'note' => $note, 'created_by' => $userId],
            );
        }
        $this->planDate($date);

        return $preview;
    }

    /**
     * Gives legs back to the automatic planner (with their team mates) and replans.
     *
     * @param  array<int, string>  $legKeys
     */
    public function removeManualChange(string $date, array $legKeys): void
    {
        $date = Carbon::parse($date)->toDateString();
        $prefixes = [];
        foreach ($legKeys as $key) {
            // outbound:<worker>:<from>:<to> - team mates share the type and the two booking ids.
            $parts = explode(':', $key);
            if (count($parts) === 4) {
                $prefixes[$parts[0].':'.$parts[2].':'.$parts[3]] = true;
            }
        }

        foreach (TransportLegOverride::whereDate('service_date', $date)->get() as $override) {
            $parts = explode(':', $override->leg_key);
            $sameTrip = count($parts) === 4 && isset($prefixes[$parts[0].':'.$parts[2].':'.$parts[3]]);
            if (in_array($override->leg_key, $legKeys, true) || ($sameTrip && $this->isTeamLeg($date, $override->leg_key))) {
                $override->delete();
            }
        }

        $this->planDate($date);
    }

    private function isTeamLeg(string $date, string $legKey): bool
    {
        $leg = TransportLeg::with(['toBooking.service', 'fromBooking.service'])->whereDate('service_date', $date)->where('leg_key', $legKey)->first();
        $booking = $leg?->toBooking ?? $leg?->fromBooking;

        return (bool) ($booking && ($booking->team_id || $booking->service?->isTeamBased()));
    }

    /**
     * @return array<string, array{mode: string, vehicle_id: ?int, allow_minutes: int}>
     */
    private function storedOverrides(string $date): array
    {
        $overrides = [];
        foreach (TransportLegOverride::whereDate('service_date', $date)->get() as $override) {
            $overrides[$override->leg_key] = [
                'mode' => $override->mode,
                'vehicle_id' => $override->vehicle_id,
                'allow_minutes' => (int) $override->allow_minutes,
            ];
        }

        return $overrides;
    }

    /**
     * Marks the legs a dispatcher decided about: on a chosen bus (optionally later than the rules allow),
     * or arranged outside the buses.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @param  array<string, array{mode: string, vehicle_id: ?int, allow_minutes: int}>  $overrides
     * @return array<int, array<string, mixed>>
     */
    private function applyOverrides(array $legs, array $overrides): array
    {
        foreach ($legs as $index => $leg) {
            $override = $overrides[$leg['key']] ?? null;
            $leg += ['pin_vehicle' => null, 'external' => false, 'manual_mode' => null];

            if ($override !== null && $override['mode'] === TransportLegOverride::MODE_EXTERNAL) {
                $leg['external'] = true;
                $leg['manual_mode'] = TransportLegOverride::MODE_EXTERNAL;
            } elseif ($override !== null && $override['vehicle_id']) {
                $leg['pin_vehicle'] = (int) $override['vehicle_id'];
                $leg['manual_mode'] = TransportLegOverride::MODE_VEHICLE;
                $leg['pickup_latest'] += $override['allow_minutes'];
                $leg['dropoff_latest'] += $override['allow_minutes'];
                if ($leg['bundle_soft']) {
                    $leg['bundle'] = null;
                }
            }

            $legs[$index] = $leg;
        }

        return $legs;
    }

    /**
     * @param  array<int, mixed>  $draft
     * @return array<string, array{0: int, 1: int}> leg key => [pickup, drop-off] in minutes
     */
    private function plannedTimes(array $draft): array
    {
        [$built, , $legRequest, , $result] = $draft;
        $pickup = [];
        $dropoff = [];
        foreach ($result['routes'] as $route) {
            foreach ($route['nodes'] as $index => $node) {
                if ($node['kind'] === RoutePlanner::PICKUP) {
                    $pickup[$node['request']] = $route['begin'][$index];
                } else {
                    $dropoff[$node['request']] = $route['begin'][$index];
                }
            }
        }

        $unserved = array_flip($result['unserved']);
        $times = [];
        foreach ($built['legs'] as $leg) {
            $requestId = $legRequest[$leg['key']] ?? null;
            if ($requestId !== null && ! isset($unserved[$requestId]) && isset($pickup[$requestId], $dropoff[$requestId])) {
                $times[$leg['key']] = [$pickup[$requestId], $dropoff[$requestId]];
            }
        }

        return $times;
    }

    /**
     * Plans a day in memory.
     *
     * @param  array<int, array<string, mixed>>  $extraBookings
     * @return array{best: array<int, mixed>, issues: array<int, array<string, mixed>>, vehicles: Collection<int, Vehicle>, is_today: bool, now_minutes: int, freeze_until: int}
     */
    private function draft(string $date, Carbon $now, array $extraBookings = [], ?array $overrides = null, bool $keepEverything = false): array
    {
        $overrides ??= $this->storedOverrides($date);
        $today = $now->toDateString();
        $issues = [];
        $depot = $this->resolveDepot();
        $vehicles = Vehicle::where('status', 'active')->orderBy('id')->get();

        if (! $depot || $depot->latitude === null || $depot->longitude === null) {
            $issues[] = ['code' => 'depot_missing'];
        }
        if ($vehicles->isEmpty()) {
            $issues[] = ['code' => 'no_active_vehicles'];
        }

        $isToday = $date === $today;
        $nowMinutes = $now->hour * 60 + $now->minute;
        $freezeUntil = $isToday ? $nowMinutes + (int) config('transport.freeze_minutes', 90) : -1;
        $notBefore = $isToday ? $nowMinutes + (int) config('transport.min_notice_minutes', 45) : 0;

        $hasDepot = $depot && $depot->latitude !== null && $depot->longitude !== null;
        // A bus of a zone starts from that zone's point and only works inside the zone.
        $zoneDepots = $hasDepot ? $this->legBuilder->zoneDepots($depot) : [];
        $vehicleList = $vehicles->map(fn (Vehicle $v): array => [
            'id' => $v->id,
            'capacity' => max(1, (int) ($v->capacity ?: config('transport.default_vehicle_capacity', 12))),
            'depot' => $zoneDepots[$v->service_zone_id] ?? TransportLegBuilder::DEPOT_KEY,
            'zone' => $v->service_zone_id ? (int) $v->service_zone_id : null,
        ])->all();
        $capacities = array_column($vehicleList, 'capacity', 'id');
        $this->vehicleSpecs = array_column($vehicleList, null, 'id');
        // After the lock the sheets are with the drivers, so a kept stop may only slip by a few minutes.
        $dayLocked = $this->isDayLocked($date, $now);
        $maxSlip = $dayLocked ? (int) config('transport.locked_plan_tolerance_minutes', 5) : null;

        $plan = function (array $starts, int $lockUntil) use ($hasDepot, $depot, $date, $vehicleList, $capacities, $notBefore, $extraBookings, $overrides, $maxSlip): array {
            $built = $hasDepot
                ? $this->legBuilder->build($date, $depot, $starts, $extraBookings)
                : ['legs' => [], 'locations' => [], 'issues' => [], 'workers_count' => 0, 'flexible' => []];
            $built['legs'] = $this->applyOverrides($built['legs'], $overrides);

            [$requests, $seeds, $legRequest, $tooLate] = $this->buildRequests(
                $built['legs'],
                $built['locations'],
                $date,
                $capacities,
                $lockUntil,
                $notBefore,
                $maxSlip,
            );

            $result = ['routes' => [], 'unserved' => []];
            if ($vehicleList !== [] && $requests !== []) {
                // With everybody kept in place only a few legs are open, so a short search is enough.
                $effort = $lockUntil === self::KEEP_EVERYTHING
                    ? 15
                    : (count($requests) > 80 ? 20 : null);
                $result = $this->planWithSplitting($requests, $vehicleList, $built['locations'], $seeds, $legRequest, $effort);
                $requests = $result['requests'];
                $legRequest = $result['leg_request'];
            }

            return [$built, $requests, $legRequest, $tooLate, $result];
        };

        $solveOnce = function (int $lockUntil) use ($plan, $date, $vehicleList): array {
            // Every booking is first planned at the time the customer booked. Only when workers are left
            // without a bus are the flexible-arrival bookings involved moved later, step by step, inside
            // their shift. Starts already published to a driver are never moved.
            $published = $this->publishedStarts($date, $lockUntil);
            $starts = $published;
            $best = $plan($starts, $lockUntil);
            $bestMissing = $this->unservedLegs($best);

            $step = max(5, (int) config('transport.flexible_arrival_shift_minutes', 30));
            $rounds = $vehicleList === [] ? 0 : (int) config('transport.flexible_arrival_rounds', 4);
            $current = $best;
            $missing = $bestMissing;

            for ($round = 0; $round < $rounds && $missing !== []; $round++) {
                $moved = false;
                foreach ($missing as $leg) {
                    foreach ([$leg['to_booking_id'], $leg['from_booking_id']] as $bookingId) {
                        $window = $bookingId === null ? null : ($current[0]['flexible'][$bookingId] ?? null);
                        if ($window === null || isset($published[$bookingId])) {
                            continue;
                        }

                        $later = min($window['max_start'], $window['start'] + $step);
                        if ($later > ($starts[$bookingId] ?? $window['start'])) {
                            $starts[$bookingId] = $later;
                            $moved = true;
                        }
                    }
                }

                if (! $moved) {
                    break;
                }

                $current = $plan($starts, $lockUntil);
                $missing = $this->unservedLegs($current);
                if (count($missing) < count($bestMissing)) {
                    $best = $current;
                    $bestMissing = $missing;
                }
            }

            return $best;
        };

        // Filling the buses evenly is a preference: when it leaves somebody without a bus, the day is
        // also planned without it, and whichever serves more workers is used.
        $solve = function (int $lockUntil) use ($solveOnce): array {
            $balanced = $solveOnce($lockUntil);
            if ((int) config('transport.min_passengers', 4) < 1 || $this->unservedLegs($balanced) === []) {
                return $balanced;
            }

            $this->planner->balanceLoads(false);
            try {
                $plain = $solveOnce($lockUntil);
            } finally {
                $this->planner->balanceLoads(true);
            }

            return count($this->unservedLegs($plain)) < count($this->unservedLegs($balanced)) ? $plain : $balanced;
        };

        // Planned twice when a plan already exists: freely, and with everybody kept exactly where they
        // are and only the open legs added. The free plan is used unless it would take away the bus of
        // somebody who has one today, so replanning never makes the day worse for a worker.
        // Once the day is locked nobody is moved any more: later bookings are only added around the others.
        $keepEverything = $keepEverything || $dayLocked;
        $hasPlan = TransportLeg::whereDate('service_date', $date)->where('status', 'planned')->exists();
        $best = $solve($keepEverything && $hasPlan ? self::KEEP_EVERYTHING : $freezeUntil);
        if ($hasPlan && $vehicleList !== [] && ! $keepEverything) {
            $kept = $solve(self::KEEP_EVERYTHING);
            $lostInFree = array_diff(
                array_column($this->unservedLegs($best), 'key'),
                array_column($this->unservedLegs($kept), 'key'),
            );
            if ($lostInFree !== []) {
                $best = $kept;
            }
        }

        return [
            'best' => $best,
            'issues' => $issues,
            'vehicles' => $vehicles,
            'is_today' => $isToday,
            'now_minutes' => $nowMinutes,
            'freeze_until' => $freezeUntil,
        ];
    }

    /**
     * Groups workers that travel together into one request and keeps published legs in place.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @param  array<string, array<string, mixed>>  $locations
     * @param  array<int, int>  $capacities
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<int, array<string, mixed>>>, 2: array<string, string>, 3: array<string, bool>}
     */
    private function buildRequests(array $legs, array $locations, string $date, array $capacities, int $freezeUntil, int $notBefore, ?int $maxSlip = null): array
    {
        $existing = TransportLeg::whereDate('service_date', $date)
            ->where('status', 'planned')
            ->whereNotNull('vehicle_id')
            ->get()
            ->keyBy('leg_key');

        $requests = [];
        $legRequest = [];
        $tooLate = [];
        $lockedNodes = [];
        $groups = [];

        // Men and women only need separate requests when they may not share a bus.
        $separate = (bool) config('transport.separate_genders', true);

        foreach ($legs as $leg) {
            // Arranged outside the buses by a dispatcher: nothing to plan.
            if ($leg['external']) {
                continue;
            }

            $previous = $existing->get($leg['key']);
            $keepsItsBus = $previous && ($leg['pin_vehicle'] === null || $leg['pin_vehicle'] === $previous->vehicle_id);

            if ($keepsItsBus && $this->isLocked($previous, $leg, $capacities, $freezeUntil)) {
                $pickedAt = $this->toMinutes($previous->planned_pickup_time);
                $droppedAt = $this->toMinutes($previous->planned_dropoff_time);
                $request = $this->request('L:'.$leg['key'], $leg, 1);
                $request['locked'] = true;
                // What was published stays as it is, even if a booking's workers ended up on two buses.
                if ($leg['bundle_soft']) {
                    $request['bundle'] = null;
                }
                $request['max_ride'] = max($request['max_ride'], $droppedAt - $pickedAt);
                $requests[] = $request;
                $legRequest[$leg['key']] = $request['id'];

                $lockedNodes[$previous->vehicle_id][] = [$previous->pickup_order, 0, RoutePlanner::node($request, RoutePlanner::PICKUP, $pickedAt, $maxSlip)];
                $lockedNodes[$previous->vehicle_id][] = [$previous->dropoff_order, 1, RoutePlanner::node($request, RoutePlanner::DROPOFF, $droppedAt, $maxSlip)];

                continue;
            }

            $leg['pickup_earliest'] = max($leg['pickup_earliest'], $notBefore);
            if ($leg['pickup_earliest'] > $leg['pickup_latest'] || $leg['pickup_earliest'] > $leg['dropoff_latest']) {
                $tooLate[$leg['key']] = true;

                continue;
            }

            $signature = implode('|', [
                $leg['origin'], $leg['destination'], $leg['pickup_earliest'], $leg['pickup_latest'],
                $leg['dropoff_earliest'], $leg['dropoff_latest'], $separate ? $leg['gender'] : null, $leg['bundle'], $leg['pin_vehicle'],
            ]);
            $groups[$signature][] = $leg;
        }

        $largestVehicle = $capacities === [] ? 1 : max($capacities);
        foreach ($groups as $members) {
            // A group that should ride together is first tried whole, never cut into bus-sized pieces up front.
            $chunks = $members[0]['bundle'] !== null ? [$members] : array_chunk($members, $largestVehicle);
            foreach ($chunks as $chunk) {
                $request = $this->request('G:'.$chunk[0]['key'], $chunk[0], count($chunk));
                $request['members'] = array_column($chunk, 'key');
                $requests[] = $request;
                foreach ($chunk as $leg) {
                    $legRequest[$leg['key']] = $request['id'];
                }
            }
        }

        $seeds = [];
        foreach ($lockedNodes as $vehicleId => $entries) {
            usort($entries, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $nodes = array_column($entries, 2);

            if ($this->planner->isFeasible($requests, $locations, $nodes, $this->vehicleSpecs[$vehicleId] ?? ['id' => $vehicleId, 'capacity' => $capacities[$vehicleId]])) {
                $seeds[$vehicleId] = $nodes;

                continue;
            }

            // The published route no longer fits (for example a capacity change): replan its legs freely.
            $released = array_flip(array_column($nodes, 'request'));
            foreach ($requests as &$request) {
                if (! empty($request['locked']) && isset($released[$request['id']])) {
                    $request['locked'] = false;
                    $request['pickup_earliest'] = max($request['pickup_earliest'], $notBefore);
                }
            }
            unset($request);
        }

        return [$requests, $seeds, $legRequest, $tooLate];
    }

    /**
     * @param  array<string, mixed>  $leg
     * @param  array<int, int>  $capacities
     */
    private function isLocked(TransportLeg $previous, array $leg, array $capacities, int $freezeUntil): bool
    {
        if ($freezeUntil < 0 || ! isset($capacities[$previous->vehicle_id])) {
            return false;
        }

        if ($previous->planned_pickup_time === null || $previous->planned_dropoff_time === null) {
            return false;
        }

        $rideMinutes = $this->toMinutes($previous->planned_dropoff_time) - $this->toMinutes($previous->planned_pickup_time);
        if ($freezeUntil === self::KEEP_EVERYTHING && ($leg['manual_mode'] ?? null) === null && $rideMinutes > $leg['max_ride']) {
            return false;
        }

        $sameRequest = $previous->origin_key === $leg['origin']
            && $previous->destination_key === $leg['destination']
            && $this->toMinutes($previous->pickup_latest) === $this->clamp($leg['pickup_latest'])
            && $this->toMinutes($previous->dropoff_latest) === $this->clamp($leg['dropoff_latest']);

        return $sameRequest && $this->toMinutes($previous->planned_pickup_time) <= $freezeUntil;
    }

    /**
     * Plans, and when a group cannot ride together, lets its members travel separately.
     *
     * @param  array<int, array<string, mixed>>  $requests
     * @param  array<int, array{id: int, capacity: int}>  $vehicles
     * @param  array<string, array<string, mixed>>  $locations
     * @param  array<int, array<int, array<string, mixed>>>  $seeds
     * @param  array<string, string>  $legRequest
     * @return array{routes: array<int, array<string, mixed>>, unserved: array<int, string>, requests: array<int, array<string, mixed>>, leg_request: array<string, string>}
     */
    private function planWithSplitting(array $requests, array $vehicles, array $locations, array $seeds, array $legRequest, ?int $effort = null): array
    {
        $result = $this->planner->plan($requests, $vehicles, $locations, $seeds, $effort);

        // Workers of one booking are kept on one bus when that works. When it does not, an ordinary
        // booking is released to be spread over the buses; a team never is.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $unserved = array_flip($result['unserved']);
            $released = [];
            foreach ($requests as $request) {
                if (isset($unserved[$request['id']], $request['bundle']) && $request['bundle_soft']) {
                    $released[$request['bundle']] = true;
                }
            }

            $next = [];
            $changed = $released !== [];

            foreach ($requests as $request) {
                if (isset($request['bundle'], $released[$request['bundle']])) {
                    $request['bundle'] = null;
                }

                if (! isset($unserved[$request['id']]) || $request['qty'] <= 1 || isset($request['bundle'])) {
                    $next[] = $request;

                    continue;
                }

                $changed = true;
                foreach ($request['members'] as $legKey) {
                    $single = $request;
                    $single['id'] = 'S:'.$legKey;
                    $single['qty'] = 1;
                    $single['members'] = [$legKey];
                    $next[] = $single;
                    $legRequest[$legKey] = $single['id'];
                }
            }

            if (! $changed) {
                break;
            }

            $requests = $next;
            $result = $this->planner->plan($requests, $vehicles, $locations, $seeds, $effort);
        }

        return $result + ['requests' => $requests, 'leg_request' => $legRequest];
    }

    /**
     * @param  array<string, mixed>  $built
     * @param  array<int, array<string, mixed>>  $issues
     * @param  Collection<int, Vehicle>  $vehicles
     * @param  array<int, array<string, mixed>>  $requests
     * @param  array<string, string>  $legRequest
     * @param  array<string, bool>  $tooLate
     * @param  array<string, mixed>  $result
     */
    private function store(string $date, Carbon $now, bool $isToday, int $nowMinutes, int $freezeUntil, array $built, array $issues, $vehicles, array $requests, array $legRequest, array $tooLate, array $result): TransportPlan
    {
        TransportLeg::whereDate('service_date', $date)->delete();
        $oldTrips = TransportTrip::whereDate('service_date', $date)->pluck('id');
        TransportTripStop::whereIn('transport_trip_id', $oldTrips)->delete();
        TransportTrip::whereIn('id', $oldTrips)->delete();

        $unservedRequests = array_flip($result['unserved']);
        $vehiclesById = $vehicles->keyBy('id');
        $placement = [];
        $tripsCount = 0;
        $vehiclesUsed = 0;
        $peakLoad = 0;

        foreach ($result['routes'] as $vehicleId => $route) {
            if ($route['nodes'] === []) {
                continue;
            }
            $vehiclesUsed++;

            foreach ($route['nodes'] as $index => $node) {
                $slot = $node['kind'] === RoutePlanner::PICKUP ? 'pickup' : 'dropoff';
                $placement[$node['request']][$slot] = ['order' => $index, 'time' => $route['begin'][$index]];
                $placement[$node['request']]['vehicle_id'] = $vehicleId;
            }

            $trips = $this->splitIntoTrips($route, $this->vehicleSpecs[$vehicleId]['depot'] ?? TransportLegBuilder::DEPOT_KEY);
            foreach ($trips as $sequence => $trip) {
                $tripsCount++;
                $peakLoad = max($peakLoad, $trip['max_load']);

                $model = TransportTrip::create([
                    'service_date' => $date,
                    'vehicle_id' => $vehicleId,
                    'driver_id' => $vehiclesById[$vehicleId]->driver_id,
                    'sequence' => $sequence + 1,
                    'planned_start_time' => $this->toTime($trip['start']),
                    'planned_end_time' => $this->toTime($trip['end']),
                    'max_load' => $trip['max_load'],
                    'drive_minutes' => $trip['drive'],
                    'status' => $this->tripStatus($trip['start'], $trip['end'], $isToday, $date < $now->toDateString(), $nowMinutes, $freezeUntil),
                ]);

                foreach ($trip['stops'] as $stopSequence => $stop) {
                    $location = $built['locations'][$stop['location']];
                    $stopModel = TransportTripStop::create([
                        'transport_trip_id' => $model->id,
                        'sequence' => $stopSequence + 1,
                        'location_type' => $location['type'],
                        'departure_point_id' => $location['departure_point_id'],
                        'customer_address_id' => $location['customer_address_id'],
                        'label' => $location['label'],
                        'latitude' => $location['lat'],
                        'longitude' => $location['lng'],
                        'planned_arrival_time' => $this->toTime($stop['arrival']),
                        'planned_departure_time' => $this->toTime($stop['departure']),
                        'load_after' => $stop['load_after'],
                    ]);

                    foreach ($stop['pickups'] as $requestId) {
                        $placement[$requestId]['pickup_stop_id'] = $stopModel->id;
                        $placement[$requestId]['trip_id'] = $model->id;
                    }
                    foreach ($stop['dropoffs'] as $requestId) {
                        $placement[$requestId]['dropoff_stop_id'] = $stopModel->id;
                    }
                }
            }
        }

        $planned = 0;
        $unserved = 0;
        $external = 0;
        $waits = [];

        foreach ($built['legs'] as $leg) {
            $requestId = $legRequest[$leg['key']] ?? null;
            $place = $requestId !== null && ! isset($unservedRequests[$requestId]) ? ($placement[$requestId] ?? null) : null;
            $isPlanned = $place !== null && isset($place['pickup'], $place['dropoff']);

            if ($leg['external']) {
                $external++;
            } elseif ($isPlanned) {
                $planned++;
                if ($leg['type'] !== TransportLeg::TYPE_OUTBOUND) {
                    $waits[] = max(0, $place['pickup']['time'] - $leg['pickup_earliest']);
                }
            } else {
                $unserved++;
            }

            TransportLeg::create([
                'service_date' => $date,
                'leg_key' => $leg['key'],
                'worker_id' => $leg['worker_id'],
                'type' => $leg['type'],
                'from_booking_id' => $leg['from_booking_id'],
                'to_booking_id' => $leg['to_booking_id'],
                'origin_key' => $leg['origin'],
                'destination_key' => $leg['destination'],
                'service_start' => $this->toTime($leg['service_start']),
                'service_end' => $this->toTime($leg['service_end']),
                'pickup_earliest' => $this->toTime($leg['pickup_earliest']),
                'pickup_latest' => $this->toTime($leg['pickup_latest']),
                'dropoff_earliest' => $this->toTime($leg['dropoff_earliest']),
                'dropoff_latest' => $this->toTime($leg['dropoff_latest']),
                'status' => $leg['external'] ? 'external' : ($isPlanned ? 'planned' : 'unserved'),
                'manual_mode' => $leg['manual_mode'],
                'unserved_reason' => $isPlanned || $leg['external'] ? null : $this->unservedReason($leg, $built['locations'], isset($tooLate[$leg['key']]), $result['routes'] ?? []),
                'vehicle_id' => $isPlanned ? $place['vehicle_id'] : null,
                'transport_trip_id' => $isPlanned ? ($place['trip_id'] ?? null) : null,
                'pickup_stop_id' => $isPlanned ? ($place['pickup_stop_id'] ?? null) : null,
                'dropoff_stop_id' => $isPlanned ? ($place['dropoff_stop_id'] ?? null) : null,
                'planned_pickup_time' => $isPlanned ? $this->toTime($place['pickup']['time']) : null,
                'planned_dropoff_time' => $isPlanned ? $this->toTime($place['dropoff']['time']) : null,
                'pickup_order' => $isPlanned ? $place['pickup']['order'] : null,
                'dropoff_order' => $isPlanned ? $place['dropoff']['order'] : null,
            ]);
        }

        return TransportPlan::updateOrCreate(
            ['service_date' => $date],
            [
                'generated_at' => $now,
                'issues' => $issues,
                'stats' => [
                    'workers' => $built['workers_count'],
                    'legs_total' => count($built['legs']),
                    'legs_planned' => $planned,
                    'legs_unserved' => $unserved,
                    'legs_external' => $external,
                    'trips' => $tripsCount,
                    'vehicles_used' => $vehiclesUsed,
                    'vehicles_available' => $vehicles->count(),
                    'peak_load' => $peakLoad,
                    'max_wait_minutes' => $waits === [] ? 0 : max($waits),
                    'average_wait_minutes' => $waits === [] ? 0 : (int) round(array_sum($waits) / count($waits)),
                ],
            ],
        );
    }

    /**
     * Cuts a vehicle's day route into depot-to-depot trips made of physical stops.
     * An empty bus with enough idle time goes back to the depot instead of waiting in the street.
     *
     * @param  array<string, mixed>  $route
     * @return array<int, array<string, mixed>>
     */
    private function splitIntoTrips(array $route, string $depot): array
    {
        $stops = $this->physicalStops($route);

        $trips = [];
        $current = null;
        $previous = null;

        $depotStop = fn (int $time, int $load, array $pickups = [], array $dropoffs = []): array => [
            'location' => $depot, 'arrival' => $time, 'first_begin' => $time, 'departure' => $time,
            'pickups' => $pickups, 'dropoffs' => $dropoffs, 'load_before' => $load, 'load_after' => $load,
        ];

        $close = function (array $trip, int $arrival, int $minutes, array $dropoffs = []) use (&$trips, $depotStop): void {
            $trip['drive'] += $minutes;
            $trip['stops'][] = $depotStop($arrival, 0, [], $dropoffs);
            $trip['start'] = $trip['stops'][0]['departure'];
            $trip['end'] = $arrival;
            $trip['max_load'] = max(array_column($trip['stops'], 'load_after'));
            $trips[] = $trip;
        };

        foreach ($stops as $stop) {
            $from = $previous['location'] ?? $depot;
            $leftAt = $previous['departure'] ?? 0;
            $minutes = $this->planner->travelMinutes($from, $stop['location']);

            if ($stop['location'] === $depot) {
                $busEmptyAfterDropoffs = ($stop['load_before'] - count($stop['dropoffs'])) === 0;
                if ($busEmptyAfterDropoffs) {
                    if ($current !== null) {
                        $close($current, $leftAt + $minutes, $minutes, $stop['dropoffs']);
                        $current = null;
                    }
                    if ($stop['pickups'] !== []) {
                        $current = ['drive' => 0, 'stops' => [$depotStop($stop['departure'], $stop['load_after'], $stop['pickups'])]];
                    }
                    $previous = $stop;

                    continue;
                }
            }

            $toDepot = $this->planner->travelMinutes($from, $depot);
            $fromDepot = $this->planner->travelMinutes($depot, $stop['location']);
            $idle = $stop['first_begin'] - $leftAt;

            if ($current !== null && $stop['load_before'] === 0 && $idle >= $toDepot + $fromDepot + 10) {
                $close($current, $leftAt + $toDepot, $toDepot);
                $current = null;
            }

            if ($current === null) {
                // An empty run from the depot, timed to reach the first stop when it is needed.
                $current = ['drive' => 0, 'stops' => [$depotStop($stop['first_begin'] - $fromDepot, $stop['load_before'])]];
                $minutes = $fromDepot;
            }

            // The bus reaches the stop when it actually drives there, even if it could have come earlier.
            $stop['arrival'] = min($stop['first_begin'], $current['stops'][array_key_last($current['stops'])]['departure'] + $minutes);
            $current['drive'] += $minutes;
            $current['stops'][] = $stop;
            $previous = $stop;
        }

        if ($current !== null) {
            $minutes = $this->planner->travelMinutes($previous['location'], $depot);
            $close($current, $previous['departure'] + $minutes, $minutes);
        }

        return $trips;
    }

    /**
     * Merges route nodes that happen at the same place and time into one stop.
     *
     * @param  array<string, mixed>  $route
     * @return array<int, array<string, mixed>>
     */
    private function physicalStops(array $route): array
    {
        $stops = [];
        $load = 0;

        foreach ($route['nodes'] as $index => $node) {
            $begin = $route['begin'][$index];
            $lastKey = array_key_last($stops);
            $sameStop = $lastKey !== null
                && $stops[$lastKey]['location'] === $node['location']
                && $begin - $stops[$lastKey]['departure'] <= self::SAME_STOP_MINUTES;

            if (! $sameStop) {
                $continuesAtSamePlace = $lastKey !== null && $stops[$lastKey]['location'] === $node['location'];
                $stops[] = [
                    'location' => $node['location'],
                    'arrival' => $continuesAtSamePlace ? $begin : min($route['arrival'][$index], $begin),
                    'first_begin' => $begin,
                    'departure' => $begin,
                    'pickups' => [],
                    'dropoffs' => [],
                    'load_before' => $load,
                    'load_after' => $load,
                ];
                $lastKey = array_key_last($stops);
            }

            $load += $node['qty'];
            $stops[$lastKey]['departure'] = max($stops[$lastKey]['departure'], $begin);
            $stops[$lastKey]['load_after'] = $load;
            $stops[$lastKey][$node['kind'] === RoutePlanner::PICKUP ? 'pickups' : 'dropoffs'][] = $node['request'];
        }

        return $stops;
    }

    private function tripStatus(int $start, int $end, bool $isToday, bool $isPast, int $nowMinutes, int $freezeUntil): string
    {
        if ($isPast) {
            return 'completed';
        }
        if (! $isToday) {
            return 'planned';
        }

        return match (true) {
            $end < $nowMinutes => 'completed',
            $start <= $nowMinutes => 'in_progress',
            $start <= $freezeUntil => 'frozen',
            default => 'planned',
        };
    }

    /**
     * Starts already given to bookings whose bus is about to leave (or has left): these stay as published.
     *
     * @return array<int, int> booking id => start in minutes from midnight
     */
    private function publishedStarts(string $date, int $freezeUntil): array
    {
        if ($freezeUntil < 0) {
            return [];
        }

        $starts = [];
        $legs = TransportLeg::whereDate('service_date', $date)
            ->where('status', 'planned')
            ->whereNotNull('to_booking_id')
            ->whereNotNull('service_start')
            ->whereNotNull('planned_pickup_time')
            ->get(['to_booking_id', 'service_start', 'planned_pickup_time']);

        foreach ($legs as $leg) {
            if ($this->toMinutes($leg->planned_pickup_time) <= $freezeUntil) {
                $starts[$leg->to_booking_id] = $this->toMinutes($leg->service_start);
            }
        }

        return $starts;
    }

    /**
     * The legs of a draft plan that no bus could take.
     *
     * @param  array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: array<string, string>, 3: array<string, bool>, 4: array<string, mixed>}  $draft
     * @return array<int, array<string, mixed>>
     */
    private function unservedLegs(array $draft): array
    {
        [$built, , $legRequest, $tooLate, $result] = $draft;
        $unserved = array_flip($result['unserved']);
        $planned = [];
        foreach ($result['routes'] as $route) {
            foreach ($route['nodes'] as $node) {
                $planned[$node['request']] = true;
            }
        }

        return array_values(array_filter($built['legs'], function (array $leg) use ($legRequest, $tooLate, $unserved, $planned): bool {
            if ($leg['external']) {
                return false;
            }

            $requestId = $legRequest[$leg['key']] ?? null;

            return isset($tooLate[$leg['key']]) || $requestId === null || isset($unserved[$requestId]) || ! isset($planned[$requestId]);
        }));
    }

    /**
     * The moment the plan of a service date is locked: the lock time of the day before.
     */
    public function lockMoment(string $date): Carbon
    {
        $lockTime = TransportSetting::current()[TransportSetting::PLAN_LOCK_TIME];

        return Carbon::parse($date)->subDay()->setTimeFromTimeString($lockTime);
    }

    public function isDayLocked(string $date, ?Carbon $now = null): bool
    {
        return ($now ?? Carbon::now())->gte($this->lockMoment($date));
    }

    /**
     * Why a worker has no bus: too late to reach, no bus allowed in the customer's zone, gender separation, or no room in time.
     *
     * @param  array<string, mixed>  $leg
     * @param  array<string, array<string, mixed>>  $locations
     * @param  array<int, array<string, mixed>>  $routes
     */
    private function unservedReason(array $leg, array $locations, bool $tooLate, array $routes = []): string
    {
        if ($tooLate) {
            return 'too_late';
        }

        $zones = array_column($this->vehicleSpecs, 'zone');
        if ($zones !== [] && ! in_array(null, $zones, true)) {
            foreach ([$leg['origin'], $leg['destination']] as $place) {
                $zone = $locations[$place]['zone'] ?? null;
                if ($zone !== null && ! in_array($zone, $zones, true)) {
                    return 'no_vehicle_in_zone';
                }
            }
        }

        if ($routes !== [] && ($leg['gender'] ?? null) !== null) {
            $request = $this->request('G:'.$leg['key'], $leg, 1);
            if ($this->planner->wouldFitWithoutGenderRule($request, $routes, $locations, $this->vehicleSpecs)) {
                return 'gender_separation';
            }
        }

        return 'no_capacity';
    }

    /**
     * @param  array<string, bool>  $targets
     * @param  array<string, array{0: int, 1: int}>  $times
     * @param  array<string, mixed>  $after
     */
    private function manualFitFailureReason(array $targets, array $times, string $mode, ?int $vehicleId, array $after): string
    {
        if ($mode !== TransportLegOverride::MODE_VEHICLE || $vehicleId === null) {
            return 'does_not_fit';
        }

        $routes = $after['best'][4]['routes'] ?? [];
        if (! isset($routes[$vehicleId])) {
            return 'does_not_fit';
        }

        $builtLegs = array_column($after['best'][0]['legs'] ?? [], null, 'key');
        $locations = $after['best'][0]['locations'] ?? [];

        foreach (array_keys($targets) as $key) {
            if (isset($times[$key]) || ! isset($builtLegs[$key])) {
                continue;
            }
            $request = $this->request('M:'.$key, $builtLegs[$key], 1);
            $request['vehicle_id'] = $vehicleId;
            if ($this->planner->wouldFitWithoutGenderRule($request, [$vehicleId => $routes[$vehicleId]], $locations, $this->vehicleSpecs)) {
                return 'gender_separation';
            }
        }

        return 'does_not_fit';
    }

    /**
     * Zones that have customers today but no bus that may enter them.
     *
     * @param  array<string, array<string, mixed>>  $locations
     * @param  Collection<int, Vehicle>  $vehicles
     * @return array<int, array<string, mixed>>
     */
    private function zonesWithoutVehicle(array $locations, $vehicles): array
    {
        if ($vehicles->isEmpty() || $vehicles->contains(fn (Vehicle $v): bool => $v->service_zone_id === null)) {
            return [];
        }

        $busy = array_unique(array_filter(array_column($locations, 'zone')));
        $missing = array_diff($busy, $vehicles->pluck('service_zone_id')->map(fn ($id): int => (int) $id)->all());

        return ServiceZone::whereIn('id', $missing)->orderBy('id')->get()
            ->map(fn (ServiceZone $zone): array => ['code' => 'zone_without_vehicle', 'zone_id' => $zone->id, 'zone_name' => $zone->name])
            ->all();
    }

    public function resolveDepot(): ?DeparturePoint
    {
        $configured = config('transport.depot_departure_point_id');
        if ($configured) {
            $depot = DeparturePoint::find($configured);
            if ($depot) {
                return $depot;
            }
        }

        return DeparturePoint::whereNotNull('latitude')->whereNotNull('longitude')->orderBy('id')->first();
    }

    /**
     * @param  array<string, mixed>  $leg
     * @return array<string, mixed>
     */
    private function request(string $id, array $leg, int $quantity): array
    {
        return [
            'id' => $id,
            'qty' => $quantity,
            'origin' => $leg['origin'],
            'destination' => $leg['destination'],
            'pickup_earliest' => $leg['pickup_earliest'],
            'pickup_latest' => $leg['pickup_latest'],
            'dropoff_earliest' => $leg['dropoff_earliest'],
            'dropoff_latest' => $leg['dropoff_latest'],
            'max_ride' => $leg['max_ride'],
            'penalise_wait' => $leg['penalise_wait'],
            'gender' => $leg['gender'],
            'bundle' => $leg['bundle'],
            'bundle_soft' => $leg['bundle_soft'],
            'team' => $leg['bundle'] !== null && ! $leg['bundle_soft'],
            'vehicle_id' => $leg['pin_vehicle'],
            'bundle_anchor' => $leg['bundle_anchor'],
            'members' => [$leg['key']],
        ];
    }

    private function clamp(int $minutes): int
    {
        return max(0, min(1439, $minutes));
    }

    private function toTime(int $minutes): string
    {
        $minutes = $this->clamp($minutes);

        return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
    }

    private function toMinutes(?string $time): int
    {
        if (! $time) {
            return 0;
        }

        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }
}
