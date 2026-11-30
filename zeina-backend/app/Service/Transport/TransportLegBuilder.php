<?php

namespace App\Service\Transport;

use App\Models\Booking;
use App\Models\CustomerAddress;
use App\Models\DeparturePoint;
use App\Models\Service;
use App\Models\ServiceZone;
use App\Models\TransportLeg;
use App\Models\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns the bookings of one day into the transport legs every worker needs:
 * gathering point -> first customer, customer -> customer, last customer -> gathering point.
 * A worker without a gathering point of their own boards at the depot.
 */
class TransportLegBuilder
{
    public const DEPOT_KEY = 'depot';

    private const INACTIVE_STATUSES = ['cancelled', 'refunded'];

    public function __construct(private TravelTimeEstimator $travel) {}

    /**
     * @param  array<int, int>  $startOverrides  booking id => start the planner chose for a flexible booking (minutes from midnight)
     * @param  array<int, array<string, mixed>>  $extraBookings  bookings that do not exist yet, to test whether they could be transported
     * @return array{
     *     legs: array<int, array<string, mixed>>,
     *     locations: array<string, array<string, mixed>>,
     *     issues: array<int, array<string, mixed>>,
     *     workers_count: int,
     *     flexible: array<int, array{start: int, max_start: int}>
     * }
     */
    public function build(string $date, DeparturePoint $depot, array $startOverrides = [], array $extraBookings = []): array
    {
        $locations = [
            self::DEPOT_KEY => [
                'type' => 'depot',
                'lat' => (float) $depot->latitude,
                'lng' => (float) $depot->longitude,
                'label' => $depot->name,
                'departure_point_id' => $depot->id,
                'customer_address_id' => null,
            ],
        ];
        $issues = [];
        $jobs = [];
        $jobsByWorker = [];
        $homes = [];
        $genders = [];
        $workerNames = [];

        // The starting point of every zone is a place of the day, also for a bus that leaves it empty.
        $zones = ServiceZone::with('departurePoint')->get()->keyBy('id');
        foreach ($zones as $zone) {
            $key = $this->pointLocation($zone->departurePoint, $depot, $locations);
            if ($key !== null) {
                $locations[$key]['type'] = 'depot';
            }
        }

        $bookings = Booking::query()
            ->with(['address', 'workers.departurePoint', 'visits', 'customer', 'service.schedules', 'team.departurePoint'])
            ->forDate($date)
            ->orderBy('id')
            ->get();

        $entries = [];
        foreach ($bookings as $booking) {
            if (in_array(strtolower((string) $booking->status), self::INACTIVE_STATUSES, true)) {
                continue;
            }

            $visit = $booking->visits->first(
                fn ($v) => Carbon::parse($v->visit_date)->toDateString() === $date
            );
            if ($visit && in_array(strtolower((string) $visit->status), self::INACTIVE_STATUSES, true)) {
                continue;
            }

            $entries[] = [
                'id' => $booking->id,
                'reference' => $booking->booking_ref ?? ('BKG-'.$booking->id),
                'start' => $this->toMinutes($visit ? $visit->start_time : $booking->start_time),
                'end' => $this->toMinutes($visit ? $visit->end_time : $booking->end_time),
                'address' => $booking->address,
                'workers' => $booking->workers,
                'service' => $booking->service,
                'started' => (bool) ($visit ? $visit->actual_start_time : $booking->actual_start_time),
                'team' => (bool) ($booking->team_id || $booking->service?->isTeamBased()),
                'team_point' => $booking->team?->departurePoint,
            ];
        }

        foreach (array_merge($entries, $extraBookings) as $entry) {
            $bookingId = $entry['id'];
            $start = $entry['start'];
            $end = $entry['end'];

            if ($start === null || $end === null || $end <= $start) {
                $issues[] = $this->issue('booking_invalid_time', $bookingId, $entry['reference']);

                continue;
            }

            $address = $entry['address'];
            if (! $address || $address->latitude === null || $address->longitude === null) {
                $issues[] = $this->issue('booking_missing_location', $bookingId, $entry['reference']);

                continue;
            }

            if (count($entry['workers']) === 0) {
                $issues[] = $this->issue('booking_without_workers', $bookingId, $entry['reference']);

                continue;
            }

            $locationKey = 'addr:'.$address->id;
            $locations[$locationKey] ??= [
                'type' => 'customer',
                'lat' => (float) $address->latitude,
                'lng' => (float) $address->longitude,
                'label' => $address->formatted_address,
                'departure_point_id' => null,
                'customer_address_id' => $address->id,
                'zone' => $this->zoneOf($address, $zones),
            ];
            $zoneId = $locations[$locationKey]['zone'];

            $duration = $end - $start;
            $maxStart = $entry['started'] ? $start : $this->latestFlexibleStart($entry['service'], $date, $start, $duration);
            if (isset($startOverrides[$bookingId])) {
                $start = max($start, $startOverrides[$bookingId]);
                $end = $start + $duration;
                $maxStart = max($maxStart, $start);
            }

            $jobs[$bookingId] = [
                'booking_id' => $bookingId,
                'start' => $start,
                'end' => $end,
                'duration' => $duration,
                'max_start' => $maxStart,
                'location' => $locationKey,
                'zone' => $zoneId,
                // A team must ride together; the workers of any other booking should, when it is possible.
                'together' => $entry['team'] ? 'team' : (count($entry['workers']) > 1 ? 'booking' : null),
                'home' => null,
            ];

            $boarding = [];
            foreach ($entry['workers'] as $worker) {
                $jobsByWorker[$worker->id][] = $bookingId;
                $workerNames[$worker->id] ??= $worker->name;
                // Without a gathering point of their own, a worker starts from the point of the zone they work in.
                $homes[$worker->id] ??= $this->pointLocation($worker->departurePoint, $depot, $locations)
                    ?? $this->pointLocation($zoneId !== null ? $zones->get($zoneId)?->departurePoint : null, $depot, $locations)
                    ?? self::DEPOT_KEY;
                $boarding[$homes[$worker->id]] = ($boarding[$homes[$worker->id]] ?? 0) + 1;
                $genders[$worker->id] ??= in_array(strtolower((string) $worker->gender), ['male', 'female'], true)
                    ? strtolower((string) $worker->gender)
                    : null;
            }

            // A team boards at one gathering point: the team's own. A team without one uses the point
            // most of its members belong to, and is reported when they do not all agree.
            if ($entry['team']) {
                $teamHome = $this->pointLocation($entry['team_point'] ?? null, $depot, $locations);
                if ($teamHome === null) {
                    arsort($boarding);
                    $teamHome = array_key_first($boarding);
                    if (count($boarding) > 1) {
                        $issues[] = $this->issue('team_mixed_points', $bookingId, $entry['reference']);
                    }
                }
                $jobs[$bookingId]['home'] = $teamHome;
            }
        }

        // One request for the whole day's travel times instead of one per pair of places.
        $this->travel->prepare(array_map(fn (array $l): array => [$l['lat'], $l['lng']], array_values($locations)));

        ksort($jobsByWorker);
        $byStart = fn (int $a, int $b): int => [$jobs[$a]['start'], $a] <=> [$jobs[$b]['start'], $b];

        // A flexible booking may not slide into the worker's next booking.
        foreach ($jobsByWorker as $workerId => $bookingIds) {
            usort($bookingIds, $byStart);
            $jobsByWorker[$workerId] = $bookingIds;

            foreach ($bookingIds as $index => $bookingId) {
                $next = $bookingIds[$index + 1] ?? null;
                if ($next === null || $jobs[$bookingId]['max_start'] <= $jobs[$bookingId]['start']) {
                    continue;
                }

                $travel = $this->directMinutes($jobs[$bookingId]['location'], $jobs[$next]['location'], $locations);
                $limit = $jobs[$next]['start'] - (int) config('transport.arrival_buffer_minutes', 10) - $travel - $jobs[$bookingId]['duration'];
                $jobs[$bookingId]['max_start'] = max($jobs[$bookingId]['start'], min($jobs[$bookingId]['max_start'], $limit));
            }
        }

        $legs = [];
        foreach ($jobsByWorker as $workerId => $bookingIds) {
            $workerJobs = array_map(fn (int $id): array => $jobs[$id], $bookingIds);

            // Buses do not cross zones, so somebody booked in two zones on one day needs a dispatcher's eye.
            $workerZones = array_unique(array_filter(array_column($workerJobs, 'zone'), fn ($zone): bool => $zone !== null));
            if (count($workerZones) > 1) {
                $issues[] = ['code' => 'worker_in_two_zones', 'worker_id' => (int) $workerId, 'worker_name' => $workerNames[$workerId] ?? null];
            }

            foreach ($this->legsForWorker((int) $workerId, $workerJobs, $homes[$workerId], $locations) as $leg) {
                $legs[] = $leg + ['gender' => $genders[$workerId]];
            }
        }

        $flexible = [];
        foreach ($jobs as $bookingId => $job) {
            if ($job['max_start'] > $job['start']) {
                $flexible[$bookingId] = ['start' => $job['start'], 'max_start' => $job['max_start']];
            }
        }

        return [
            'legs' => $legs,
            'locations' => $locations,
            'issues' => $issues,
            'workers_count' => count($jobsByWorker),
            'flexible' => $flexible,
        ];
    }

    /**
     * For a flexible-arrival service the work may start later than booked, as long as it
     * still ends inside the shift the customer chose. Returns the latest allowed start.
     */
    private function latestFlexibleStart(?Service $service, string $date, int $start, int $duration): int
    {
        if (! $service || ! $service->flexible_arrival) {
            return $start;
        }

        $day = strtolower(Carbon::parse($date)->format('l'));
        $shiftEnd = null;
        foreach ($service->schedules as $shift) {
            $from = $this->toMinutes($shift->start_time);
            $to = $this->toMinutes($shift->end_time);
            if ($shift->is_active && strtolower((string) $shift->day) === $day && $from !== null && $to !== null && $from <= $start && $start <= $to) {
                $shiftEnd = max($shiftEnd ?? 0, $to);
            }
        }

        if ($shiftEnd === null) {
            return $start;
        }

        $latest = min($shiftEnd - $duration, $start + (int) config('transport.flexible_arrival_max_minutes', 120));

        return max($start, $latest);
    }

    /**
     * The zone a customer lives in: the one saved with the address, or the active zone around its position.
     *
     * @param  Collection<int, ServiceZone>  $zones
     */
    private function zoneOf(CustomerAddress $address, $zones): ?int
    {
        if ($address->service_zone_id && $zones->has($address->service_zone_id)) {
            return (int) $address->service_zone_id;
        }

        $zone = $zones->first(fn (ServiceZone $zone): bool => $zone->status === 'active'
            && $zone->containsPoint((float) $address->latitude, (float) $address->longitude));

        return $zone ? (int) $zone->id : null;
    }

    /**
     * The place a bus of each zone starts from and returns to.
     *
     * @return array<int, string> zone id => location key
     */
    public function zoneDepots(DeparturePoint $depot): array
    {
        $keys = [];
        foreach (ServiceZone::with('departurePoint')->get() as $zone) {
            $point = $zone->departurePoint;
            if ($point && $point->latitude !== null && $point->longitude !== null) {
                $keys[$zone->id] = $point->id === $depot->id ? self::DEPOT_KEY : 'dp:'.$point->id;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, array<string, mixed>>  $locations
     */
    private function pointLocation(?DeparturePoint $point, DeparturePoint $depot, array &$locations): ?string
    {
        if (! $point || $point->latitude === null || $point->longitude === null) {
            return null;
        }
        if ($point->id === $depot->id) {
            return self::DEPOT_KEY;
        }

        $key = 'dp:'.$point->id;
        $locations[$key] ??= [
            'type' => 'point',
            'lat' => (float) $point->latitude,
            'lng' => (float) $point->longitude,
            'label' => $point->name,
            'departure_point_id' => $point->id,
            'customer_address_id' => null,
        ];

        return $key;
    }

    /**
     * @param  array<int, array<string, mixed>>  $jobs  the worker's bookings in time order
     * @param  array<string, array<string, mixed>>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function legsForWorker(int $workerId, array $jobs, string $home, array $locations): array
    {
        $directGap = (int) config('transport.direct_transfer_max_gap_minutes', 90);
        $legs = [];
        $last = count($jobs) - 1;

        foreach ($jobs as $index => $job) {
            if ($index === 0) {
                $legs[] = $this->outboundLeg($workerId, $job, $job['home'] ?? $home, $locations);
            }

            if ($index === $last) {
                $legs[] = $this->returnLeg($workerId, $job, $job['home'] ?? $home, $locations);

                continue;
            }

            $next = $jobs[$index + 1];
            $gap = $next['start'] - $job['end'];

            if ($gap <= $directGap) {
                // Two bookings in a row at the same address: the worker simply stays there.
                if ($next['location'] !== $job['location']) {
                    $legs[] = $this->transferLeg($workerId, $job, $next, $locations);
                }
            } else {
                $legs[] = $this->returnLeg($workerId, $job, $job['home'] ?? $home, $locations);
                $legs[] = $this->outboundLeg($workerId, $next, $next['home'] ?? $home, $locations);
            }
        }

        return $legs;
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, array<string, mixed>>  $locations
     * @return array<string, mixed>
     */
    private function outboundLeg(int $workerId, array $job, string $home, array $locations): array
    {
        $direct = $this->directMinutes($home, $job['location'], $locations);
        $maxRide = $this->maxRide($direct);
        $buffer = (int) config('transport.arrival_buffer_minutes', 10);
        $dropoffLatest = $job['start'] - $buffer;
        $dropoffEarliest = $job['start'] - $buffer - (int) config('transport.max_early_arrival_minutes', 30);

        return [
            'key' => TransportLeg::TYPE_OUTBOUND.":{$workerId}:0:{$job['booking_id']}",
            'worker_id' => $workerId,
            'type' => TransportLeg::TYPE_OUTBOUND,
            'from_booking_id' => null,
            'to_booking_id' => $job['booking_id'],
            'origin' => $home,
            'destination' => $job['location'],
            'pickup_earliest' => max(0, $dropoffEarliest - $maxRide),
            'pickup_latest' => max(0, $dropoffLatest - $direct),
            'dropoff_earliest' => max(0, $dropoffEarliest),
            'dropoff_latest' => max(0, $dropoffLatest),
            'direct_minutes' => $direct,
            'max_ride' => $maxRide,
            'penalise_wait' => false,
            'bundle' => $job['together'] ? 'out:'.$job['booking_id'] : null,
            'bundle_soft' => $job['together'] === 'booking',
            'bundle_anchor' => RoutePlanner::DROPOFF,
            'service_start' => $job['start'],
            'service_end' => $job['end'],
        ];
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, array<string, mixed>>  $locations
     * @return array<string, mixed>
     */
    private function returnLeg(int $workerId, array $job, string $home, array $locations): array
    {
        $direct = $this->directMinutes($job['location'], $home, $locations);
        $maxRide = $this->maxRide($direct);
        $pickupLatest = $job['end'] + (int) config('transport.max_wait_minutes', 30);

        return [
            'key' => TransportLeg::TYPE_RETURN.":{$workerId}:{$job['booking_id']}:0",
            'worker_id' => $workerId,
            'type' => TransportLeg::TYPE_RETURN,
            'from_booking_id' => $job['booking_id'],
            'to_booking_id' => null,
            'origin' => $job['location'],
            'destination' => $home,
            'pickup_earliest' => $job['end'],
            'pickup_latest' => $pickupLatest,
            'dropoff_earliest' => $job['end'],
            'dropoff_latest' => $pickupLatest + $maxRide,
            'direct_minutes' => $direct,
            'max_ride' => $maxRide,
            'penalise_wait' => true,
            'bundle' => $job['together'] ? 'ret:'.$job['booking_id'] : null,
            'bundle_soft' => $job['together'] === 'booking',
            'bundle_anchor' => RoutePlanner::PICKUP,
            'service_start' => $job['start'],
            'service_end' => $job['end'],
        ];
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @param  array<string, array<string, mixed>>  $locations
     * @return array<string, mixed>
     */
    private function transferLeg(int $workerId, array $from, array $to, array $locations): array
    {
        $direct = $this->directMinutes($from['location'], $to['location'], $locations);

        return [
            'key' => TransportLeg::TYPE_TRANSFER.":{$workerId}:{$from['booking_id']}:{$to['booking_id']}",
            'worker_id' => $workerId,
            'type' => TransportLeg::TYPE_TRANSFER,
            'from_booking_id' => $from['booking_id'],
            'to_booking_id' => $to['booking_id'],
            'origin' => $from['location'],
            'destination' => $to['location'],
            'pickup_earliest' => $from['end'],
            'pickup_latest' => $from['end'] + (int) config('transport.max_wait_minutes', 30),
            'dropoff_earliest' => $from['end'],
            'dropoff_latest' => max(0, $to['start'] - (int) config('transport.arrival_buffer_minutes', 10)),
            'direct_minutes' => $direct,
            'max_ride' => $this->maxRide($direct),
            'penalise_wait' => true,
            'bundle' => $from['together'] ? 'trf:'.$from['booking_id'].':'.$to['booking_id'] : null,
            'bundle_soft' => $from['together'] === 'booking',
            'bundle_anchor' => RoutePlanner::PICKUP,
            'service_start' => $to['start'],
            'service_end' => $to['end'],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $locations
     */
    private function directMinutes(string $from, string $to, array $locations): int
    {
        if ($from === $to) {
            return 0;
        }

        return $this->travel->minutesBetween(
            $locations[$from]['lat'],
            $locations[$from]['lng'],
            $locations[$to]['lat'],
            $locations[$to]['lng'],
        ) + (int) config('transport.stop_service_minutes', 3);
    }

    private function maxRide(int $directMinutes): int
    {
        return max((int) config('transport.max_ride_minutes', 75), $directMinutes * 2 + 10);
    }

    private function toMinutes(?string $time): ?int
    {
        if (! $time || ! preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return null;
        }

        return ((int) $matches[1]) * 60 + (int) $matches[2];
    }

    /**
     * @return array{code: string, booking_id: int, booking_ref: string}
     */
    private function issue(string $code, int $bookingId, string $reference): array
    {
        return ['code' => $code, 'booking_id' => $bookingId, 'booking_ref' => $reference];
    }
}
