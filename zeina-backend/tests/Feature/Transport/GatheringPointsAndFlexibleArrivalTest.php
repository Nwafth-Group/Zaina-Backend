<?php

namespace Tests\Feature\Transport;

use App\Models\DeparturePoint;
use App\Models\Service;
use App\Models\ServiceSchedule;
use App\Models\TransportLeg;
use App\Models\TransportTripStop;
use App\Models\Worker;
use App\Service\Booking\BookingScheduleConflictService;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class GatheringPointsAndFlexibleArrivalTest extends TestCase
{
    use BuildsTransportScenarios;
    use RefreshDatabase;

    /** A Tuesday. */
    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        // Routing is tested here with shared buses; the separation of men and women has its own tests.
        config(['transport.separate_genders' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->createDepot();
    }

    private function gatheringPoint(string $name, float $north, float $east = 0.0): DeparturePoint
    {
        return DeparturePoint::create([
            'name' => $name,
            'address' => $name,
            'latitude' => self::DEPOT_LAT + $north / 111.0,
            'longitude' => self::DEPOT_LNG + $east / 96.0,
        ]);
    }

    private function flexibleService(string $shiftStart, string $shiftEnd): Service
    {
        $service = Service::factory()->create(['flexible_arrival' => true]);
        ServiceSchedule::create([
            'service_id' => $service->id,
            'day' => 'tuesday',
            'start_time' => $shiftStart,
            'end_time' => $shiftEnd,
            'is_active' => true,
        ]);

        return $service;
    }

    public function test_workers_board_at_their_own_gathering_points_and_are_brought_back_there(): void
    {
        $this->createBus();
        $north = $this->gatheringPoint('تجمع الشمال', 4);
        $south = $this->gatheringPoint('تجمع الجنوب', -4);
        $fromNorth = Worker::factory()->create(['status' => 'active', 'departure_point_id' => $north->id]);
        $fromSouth = Worker::factory()->create(['status' => 'active', 'departure_point_id' => $south->id]);
        $fromDepot = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(1, 6), [$fromNorth, $fromSouth, $fromDepot]);

        $plan = app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertSame(0, $plan->stats['legs_unserved']);

        $boardingPoint = fn (Worker $worker): ?int => TransportTripStop::find(
            TransportLeg::where('worker_id', $worker->id)->where('type', 'outbound')->value('pickup_stop_id')
        )->departure_point_id;
        $returnPoint = fn (Worker $worker): ?int => TransportTripStop::find(
            TransportLeg::where('worker_id', $worker->id)->where('type', 'return')->value('dropoff_stop_id')
        )->departure_point_id;

        $this->assertSame($north->id, $boardingPoint($fromNorth));
        $this->assertSame($south->id, $boardingPoint($fromSouth));
        $this->assertSame($north->id, $returnPoint($fromNorth));
        $this->assertSame($south->id, $returnPoint($fromSouth));
        $this->assertSame('point', TransportTripStop::where('departure_point_id', $north->id)->value('location_type'));
        $this->assertSame('depot', TransportTripStop::find(
            TransportLeg::where('worker_id', $fromDepot->id)->where('type', 'outbound')->value('pickup_stop_id')
        )->location_type);

        // Collecting the workers is part of the trip: everybody still arrives 10 minutes before 09:00,
        // and whoever boards first leaves earlier than whoever boards last.
        foreach (TransportLeg::where('type', 'outbound')->get() as $leg) {
            $this->assertLessThanOrEqual($this->minutes('08:50'), $this->minutes($leg->planned_dropoff_time));
            $this->assertLessThan($this->minutes($leg->planned_dropoff_time), $this->minutes($leg->planned_pickup_time));
        }
        $pickups = TransportLeg::where('type', 'outbound')->pluck('planned_pickup_time')->unique();
        $this->assertGreaterThan(1, $pickups->count());
    }

    public function test_flexible_arrival_lets_one_bus_serve_two_distant_bookings_of_the_same_shift(): void
    {
        $this->createBus();
        $east = $this->createAddress(0, 6);
        $west = $this->createAddress(0, -6);

        // Fixed start: one bus cannot be at both ends of the city for 08:00.
        $fixedA = $this->createBooking(self::DATE, '08:00', '10:00', $east, [Worker::factory()->create(['status' => 'active'])]);
        $fixedB = $this->createBooking(self::DATE, '08:00', '11:00', $west, [Worker::factory()->create(['status' => 'active'])]);
        $plan = app(TransportPlanService::class)->planDate(self::DATE);
        $this->assertGreaterThan(0, $plan->stats['legs_unserved']);

        // Same bookings on a service with flexible arrival inside an 08:00-13:00 shift.
        $service = $this->flexibleService('08:00:00', '13:00:00');
        $fixedA->update(['service_id' => $service->id]);
        $fixedB->update(['service_id' => $service->id]);
        $plan = app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $this->assertSame(4, $plan->stats['legs_planned']);

        $starts = TransportLeg::where('type', 'outbound')->pluck('service_start')->map(fn ($t) => $this->minutes($t))->sort()->values();
        $this->assertSame($this->minutes('08:00'), $starts[0]);
        $this->assertGreaterThan($this->minutes('08:00'), $starts[1]);
        $this->assertLessThanOrEqual($this->minutes('10:00'), $starts[1], 'Moved by at most the configured two hours.');

        foreach (TransportLeg::where('type', 'outbound')->with('toBooking')->get() as $outbound) {
            $start = $this->minutes($outbound->service_start);
            $end = $this->minutes($outbound->service_end);

            // The booked length of work, starting after the worker arrived and ending inside the shift.
            $booked = $this->minutes($outbound->toBooking->end_time) - $this->minutes($outbound->toBooking->start_time);
            $this->assertSame($booked, $end - $start);
            $this->assertLessThanOrEqual($start - 10, $this->minutes($outbound->planned_dropoff_time));
            $this->assertLessThanOrEqual($this->minutes('13:00'), $end);

            // The trip back follows the moved end time.
            $return = TransportLeg::where('worker_id', $outbound->worker_id)->where('type', 'return')->firstOrFail();
            $this->assertGreaterThanOrEqual($end, $this->minutes($return->planned_pickup_time));
            $this->assertLessThanOrEqual($end + 30, $this->minutes($return->planned_pickup_time));
        }
    }

    public function test_a_full_day_with_gathering_points_and_flexible_shifts_is_planned_and_drivable(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->createBus(12);
        }
        $points = [$this->gatheringPoint('تجمع 1', 4, 2), $this->gatheringPoint('تجمع 2', -4, 1.2), $this->gatheringPoint('تجمع 3', 0.8, -4), null];
        $flexible = $this->flexibleService('08:00:00', '18:00:00');

        // Forty workers from four boarding places (a team boards together), going to four districts
        // in opposite directions. With fixed starts three buses cannot do this day; see the next test.
        $districts = [[6, 0], [0, 6], [-6, 0], [0, -5]];
        $waves = [['08:00', '10:00'], ['08:00', '12:00'], ['09:00', '14:00'], ['11:00', '13:00'], ['13:00', '17:00']];
        $sizes = [4, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 2];
        foreach ($sizes as $index => $size) {
            [$start, $end] = $waves[$index % count($waves)];
            [$north, $east] = $districts[$index % count($districts)];
            $workers = Worker::factory()->count($size)->create(['status' => 'active', 'departure_point_id' => $points[$index % 4]?->id])->all();
            $booking = $this->createBooking(self::DATE, $start, $end, $this->createAddress($north + (($index * 37) % 7 - 3) * 0.4, $east + (($index * 53) % 7 - 3) * 0.4), $workers);
            $booking->update(['service_id' => $flexible->id]);
        }

        $plan = app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertSame(40, $plan->stats['workers']);
        $this->assertSame(80, $plan->stats['legs_total']);
        $this->assertSame(0, $plan->stats['legs_unserved']);
        $this->assertLessThanOrEqual(12, $plan->stats['peak_load']);
        $this->assertLessThanOrEqual(30, $plan->stats['max_wait_minutes']);
        $this->assertPlanIsDrivable();

        // Every worker arrives before the start their booking was given, and that start is inside the allowed two hours.
        foreach (TransportLeg::where('type', 'outbound')->with('toBooking')->get() as $leg) {
            $booked = $this->minutes($leg->toBooking->start_time);
            $this->assertLessThanOrEqual($this->minutes($leg->service_start) - 10, $this->minutes($leg->planned_dropoff_time));
            $this->assertGreaterThanOrEqual($booked, $this->minutes($leg->service_start));
            $this->assertLessThanOrEqual($booked + 120, $this->minutes($leg->service_start));
        }
    }

    public function test_the_same_day_with_fixed_starts_leaves_workers_without_a_bus(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->createBus(12);
        }
        $points = [$this->gatheringPoint('تجمع 1', 4, 2), $this->gatheringPoint('تجمع 2', -4, 1.2), $this->gatheringPoint('تجمع 3', 0.8, -4), null];
        $districts = [[6, 0], [0, 6], [-6, 0], [0, -5]];
        $waves = [['08:00', '10:00'], ['08:00', '12:00'], ['09:00', '14:00'], ['11:00', '13:00'], ['13:00', '17:00']];
        $sizes = [4, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 2];

        foreach ($sizes as $index => $size) {
            [$start, $end] = $waves[$index % count($waves)];
            [$north, $east] = $districts[$index % count($districts)];
            $workers = Worker::factory()->count($size)->create(['status' => 'active', 'departure_point_id' => $points[$index % 4]?->id])->all();
            $this->createBooking(self::DATE, $start, $end, $this->createAddress($north + (($index * 37) % 7 - 3) * 0.4, $east + (($index * 53) % 7 - 3) * 0.4), $workers);
        }

        $plan = app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertGreaterThan(0, $plan->stats['legs_unserved']);
        $this->assertPlanIsDrivable();
    }

    public function test_a_service_without_flexible_arrival_keeps_its_booked_start(): void
    {
        $this->createBus();
        $service = $this->flexibleService('08:00:00', '13:00:00');
        $service->update(['flexible_arrival' => false]);
        $booking = $this->createBooking(self::DATE, '08:00', '10:00', $this->createAddress(5), [Worker::factory()->create(['status' => 'active'])]);
        $booking->update(['service_id' => $service->id]);

        app(TransportPlanService::class)->planDate(self::DATE);

        $outbound = TransportLeg::where('type', 'outbound')->firstOrFail();
        $this->assertSame('08:00:00', $outbound->service_start);
        $this->assertLessThanOrEqual($this->minutes('07:50'), $this->minutes($outbound->planned_dropoff_time));
    }

    public function test_a_flexible_booking_never_slides_into_the_workers_next_booking(): void
    {
        $this->createBus();
        $service = $this->flexibleService('08:00:00', '14:00:00');
        $worker = Worker::factory()->create(['status' => 'active']);
        $first = $this->createBooking(self::DATE, '08:00', '10:00', $this->createAddress(5), [$worker]);
        $first->update(['service_id' => $service->id]);
        $this->createBooking(self::DATE, '11:00', '13:00', $this->createAddress(6), [$worker]);

        $plan = app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $transfer = TransportLeg::where('type', 'transfer')->firstOrFail();
        $this->assertLessThanOrEqual($this->minutes('10:50'), $this->minutes($transfer->planned_dropoff_time));
    }

    public function test_the_gap_between_two_bookings_of_a_worker_is_the_travel_time_not_a_fixed_hour(): void
    {
        $conflicts = app(BookingScheduleConflictService::class);
        $worker = Worker::factory()->create(['status' => 'active']);
        $home = $this->createAddress(3);
        $this->createBooking(self::DATE, '08:00', '10:00', $home, [$worker]);

        $near = $this->createAddress(4);     // about 1 km away
        $far = $this->createAddress(-15);    // about 18 km away

        // Same address: no gap needed at all.
        $this->assertNull($conflicts->checkWorkerConflict($worker, self::DATE, '10:00:00', '12:00:00', null, true, $home->id));
        // A neighbour 30 minutes later is fine; under the old rule this needed a full hour.
        $this->assertNull($conflicts->checkWorkerConflict($worker, self::DATE, '10:30:00', '12:30:00', null, true, $near->id));
        // ...but not with only 5 minutes to get there.
        $this->assertNotNull($conflicts->checkWorkerConflict($worker, self::DATE, '10:05:00', '12:05:00', null, true, $near->id));
        // Across the city an hour is no longer enough.
        $this->assertNotNull($conflicts->checkWorkerConflict($worker, self::DATE, '11:00:00', '13:00:00', null, true, $far->id));
        $this->assertNull($conflicts->checkWorkerConflict($worker, self::DATE, '11:30:00', '13:30:00', null, true, $far->id));
        // Address not known yet: fall back to the safe default of one hour.
        $this->assertNotNull($conflicts->checkWorkerConflict($worker, self::DATE, '10:45:00', '12:45:00'));
        $this->assertNull($conflicts->checkWorkerConflict($worker, self::DATE, '11:00:00', '13:00:00'));
        // Overlap is still an overlap, and the same applies before the existing booking.
        $this->assertNotNull($conflicts->checkWorkerConflict($worker, self::DATE, '09:00:00', '11:00:00', null, true, $home->id));
        $this->assertNotNull($conflicts->checkWorkerConflict($worker, self::DATE, '05:30:00', '07:30:00', null, true, $far->id));
        $this->assertSame([$worker->id], $conflicts->getBusyWorkerIdsForSlot([$worker->id], self::DATE, '11:00:00', '13:00:00', null, true, $far->id));
        $this->assertSame([], $conflicts->getBusyWorkerIdsForSlot([$worker->id], self::DATE, '10:30:00', '12:30:00', null, true, $near->id));
    }
}
