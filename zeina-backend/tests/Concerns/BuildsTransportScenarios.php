<?php

namespace Tests\Concerns;

use App\Models\Booking;
use App\Models\BookingAssignment;
use App\Models\CustomerAddress;
use App\Models\DeparturePoint;
use App\Models\Driver;
use App\Models\Service;
use App\Models\TransportLeg;
use App\Models\TransportTrip;
use App\Models\Vehicle;
use App\Models\Worker;
use App\Service\Transport\TravelTimeEstimator;
use Illuminate\Support\Carbon;

/**
 * Small builders for transport planning tests. The depot sits in central Cairo
 * and customers are placed a given number of kilometres away from it.
 */
trait BuildsTransportScenarios
{
    protected const DEPOT_LAT = 30.0444;

    protected const DEPOT_LNG = 31.2357;

    protected function createDepot(): DeparturePoint
    {
        return DeparturePoint::create([
            'name' => 'مقر الشركة',
            'address' => 'وسط البلد',
            'latitude' => self::DEPOT_LAT,
            'longitude' => self::DEPOT_LNG,
        ]);
    }

    protected function createBus(int $capacity = 12, bool $withDriver = true): Vehicle
    {
        $driver = $withDriver ? Driver::create([
            'name' => 'سائق '.fake()->unique()->numberBetween(1, 9999),
            'mobile' => fake()->unique()->numerify('010########'),
            'gender' => 'male',
            'status' => 'active',
        ]) : null;

        return Vehicle::factory()->create(['capacity' => $capacity, 'driver_id' => $driver?->id]);
    }

    /**
     * An address roughly $north / $east kilometres away from the depot.
     */
    protected function createAddress(float $north, float $east = 0.0): CustomerAddress
    {
        return CustomerAddress::factory()->create([
            'latitude' => self::DEPOT_LAT + $north / 111.0,
            'longitude' => self::DEPOT_LNG + $east / 96.0,
        ]);
    }

    /**
     * @param  array<int, Worker>  $workers
     */
    protected function createBooking(string $date, string $start, string $end, CustomerAddress $address, array $workers, bool $team = false): Booking
    {
        $booking = Booking::factory()->create([
            'service_id' => Service::factory()->create(['is_team_based' => $team]),
            'booking_date' => $date,
            'start_time' => $start.':00',
            'end_time' => $end.':00',
            'address_id' => $address->id,
            'status' => 'Upcoming',
        ]);

        foreach ($workers as $worker) {
            BookingAssignment::create([
                'booking_id' => $booking->id,
                'worker_id' => $worker->id,
                'status' => 'active',
                'assigned_at' => Carbon::now(),
            ]);
        }

        return $booking;
    }

    protected function minutes(string $time): int
    {
        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }

    /**
     * The stored trips must be something a driver can really do: stops in time order,
     * enough minutes to drive between them, one trip at a time per bus, every leg inside its window.
     */
    protected function assertPlanIsDrivable(): void
    {
        $estimator = app(TravelTimeEstimator::class);
        $dwell = (int) config('transport.stop_service_minutes');

        foreach (TransportTrip::with('stops')->get()->groupBy('vehicle_id') as $trips) {
            $busyUntil = 0;
            foreach ($trips->sortBy('planned_start_time') as $trip) {
                $this->assertGreaterThanOrEqual($busyUntil, $this->minutes($trip->planned_start_time), 'A bus cannot run two trips at once.');
                $busyUntil = $this->minutes($trip->planned_end_time);

                $previous = null;
                foreach ($trip->stops as $stop) {
                    $this->assertLessThanOrEqual($this->minutes($stop->planned_departure_time), $this->minutes($stop->planned_arrival_time));
                    if ($previous) {
                        $drive = $estimator->minutesBetween($previous->latitude, $previous->longitude, $stop->latitude, $stop->longitude);
                        $needed = $drive === 0 && $previous->label === $stop->label ? 0 : $drive + $dwell;
                        $this->assertGreaterThanOrEqual(
                            $this->minutes($previous->planned_departure_time) + $needed,
                            $this->minutes($stop->planned_arrival_time),
                            "Trip {$trip->id}: not enough time to drive to stop {$stop->sequence}.",
                        );
                    }
                    $previous = $stop;
                }
            }
        }

        foreach (TransportLeg::where('status', 'planned')->get() as $leg) {
            $pickedAt = $this->minutes($leg->planned_pickup_time);
            $droppedAt = $this->minutes($leg->planned_dropoff_time);
            $this->assertNotNull($leg->pickup_stop_id);
            $this->assertNotNull($leg->dropoff_stop_id);
            $this->assertLessThan($droppedAt, $pickedAt);
            $this->assertGreaterThanOrEqual($this->minutes($leg->pickup_earliest), $pickedAt);
            $this->assertLessThanOrEqual($this->minutes($leg->pickup_latest), $pickedAt);
            $this->assertLessThanOrEqual($this->minutes($leg->dropoff_latest), $droppedAt);
        }
    }
}
