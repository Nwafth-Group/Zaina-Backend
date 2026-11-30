<?php

namespace Tests\Feature\Transport;

use App\Models\TransportLeg;
use App\Models\TransportPlan;
use App\Models\TransportTrip;
use App\Models\Worker;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class TransportPlanningTest extends TestCase
{
    use BuildsTransportScenarios;
    use RefreshDatabase;

    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        // Routing is tested here with shared buses; the separation of men and women has its own tests.
        config(['transport.separate_genders' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->createDepot();
    }

    private function plan(): TransportPlan
    {
        return app(TransportPlanService::class)->planDate(self::DATE);
    }

    public function test_single_booking_gets_an_outbound_and_a_return_leg_inside_the_time_rules(): void
    {
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);

        $plan = $this->plan();

        $this->assertSame(2, $plan->stats['legs_planned']);
        $this->assertSame(0, $plan->stats['legs_unserved']);

        $outbound = TransportLeg::where('type', 'outbound')->firstOrFail();
        $return = TransportLeg::where('type', 'return')->firstOrFail();

        // Dropped at the customer 10 to 40 minutes before the 09:00 start.
        $droppedAt = $this->minutes($outbound->planned_dropoff_time);
        $this->assertGreaterThanOrEqual($this->minutes('08:20'), $droppedAt);
        $this->assertLessThanOrEqual($this->minutes('08:50'), $droppedAt);

        // Collected within 30 minutes of the 11:00 end.
        $pickedAt = $this->minutes($return->planned_pickup_time);
        $this->assertGreaterThanOrEqual($this->minutes('11:00'), $pickedAt);
        $this->assertLessThanOrEqual($this->minutes('11:30'), $pickedAt);
    }

    public function test_idle_bus_returns_to_the_depot_between_drop_off_and_pick_up(): void
    {
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '13:00', $this->createAddress(5), [$worker]);

        $this->plan();

        $trips = TransportTrip::with('stops')->orderBy('planned_start_time')->get();
        $this->assertCount(2, $trips);
        foreach ($trips as $trip) {
            $this->assertSame('depot', $trip->stops->first()->location_type);
            $this->assertSame('depot', $trip->stops->last()->location_type);
        }
        $this->assertLessThan($this->minutes('10:00'), $this->minutes($trips[0]->planned_end_time));
        $this->assertGreaterThan($this->minutes('12:00'), $this->minutes($trips[1]->planned_start_time));
    }

    public function test_a_team_going_to_one_address_shares_one_stop(): void
    {
        $this->createBus();
        $team = Worker::factory()->count(4)->create(['status' => 'active'])->all();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(6), $team);

        $plan = $this->plan();

        $this->assertSame(8, $plan->stats['legs_planned']);
        $this->assertSame(4, $plan->stats['peak_load']);
        $this->assertSame(1, TransportLeg::where('type', 'outbound')->distinct()->count('dropoff_stop_id'));
        $this->assertSame(1, TransportLeg::where('type', 'return')->distinct()->count('pickup_stop_id'));
    }

    public function test_a_bus_never_carries_more_than_its_capacity(): void
    {
        $this->createBus(12);
        $this->createBus(12);
        $address = $this->createAddress(4);
        for ($i = 0; $i < 20; $i++) {
            $this->createBooking(self::DATE, '09:00', '11:00', $address, [Worker::factory()->create(['status' => 'active'])]);
        }

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $this->assertLessThanOrEqual(12, $plan->stats['peak_load']);
        $this->assertLessThanOrEqual(12, (int) TransportTrip::max('max_load'));
        $this->assertSame(2, $plan->stats['vehicles_used']);
    }

    public function test_workers_beyond_the_fleet_capacity_are_reported_as_unserved(): void
    {
        $this->createBus(12);
        $address = $this->createAddress(15);
        for ($i = 0; $i < 14; $i++) {
            $this->createBooking(self::DATE, '09:00', '11:00', $address, [Worker::factory()->create(['status' => 'active'])]);
        }

        $plan = $this->plan();

        $this->assertSame(12, TransportLeg::where('type', 'outbound')->where('status', 'planned')->count());
        $this->assertSame(2, TransportLeg::where('type', 'outbound')->where('status', 'unserved')->count());
        $this->assertSame('no_capacity', TransportLeg::where('status', 'unserved')->value('unserved_reason'));
        $this->assertGreaterThan(0, $plan->stats['legs_unserved']);
    }

    public function test_close_bookings_of_one_worker_are_linked_with_a_direct_transfer(): void
    {
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $first = $this->createBooking(self::DATE, '08:00', '10:00', $this->createAddress(4), [$worker]);
        $second = $this->createBooking(self::DATE, '11:00', '13:00', $this->createAddress(6), [$worker]);

        $plan = $this->plan();

        $this->assertSame(['outbound', 'return', 'transfer'], TransportLeg::orderBy('type')->pluck('type')->all());
        $transfer = TransportLeg::where('type', 'transfer')->firstOrFail();
        $this->assertSame($first->id, $transfer->from_booking_id);
        $this->assertSame($second->id, $transfer->to_booking_id);
        $this->assertLessThanOrEqual($this->minutes('10:30'), $this->minutes($transfer->planned_pickup_time));
        $this->assertLessThanOrEqual($this->minutes('10:50'), $this->minutes($transfer->planned_dropoff_time));
        $this->assertSame(0, $plan->stats['legs_unserved']);
    }

    public function test_distant_bookings_of_one_worker_go_through_the_depot(): void
    {
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '08:00', '10:00', $this->createAddress(4), [$worker]);
        $this->createBooking(self::DATE, '14:00', '16:00', $this->createAddress(6), [$worker]);

        $this->plan();

        $this->assertSame(2, TransportLeg::where('type', 'outbound')->count());
        $this->assertSame(2, TransportLeg::where('type', 'return')->count());
        $this->assertSame(0, TransportLeg::where('type', 'transfer')->count());
    }

    public function test_cancelled_bookings_and_bookings_without_workers_are_not_transported(): void
    {
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $cancelled = $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);
        $cancelled->update(['status' => 'cancelled']);
        $unassigned = $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), []);

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_total']);
        $this->assertSame('booking_without_workers', $plan->issues[0]['code']);
        $this->assertSame($unassigned->id, $plan->issues[0]['booking_id']);
    }

    public function test_missing_fleet_or_depot_is_reported_instead_of_failing(): void
    {
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);

        $plan = $this->plan();

        $this->assertContains('no_active_vehicles', array_column($plan->issues, 'code'));
        $this->assertSame(2, $plan->stats['legs_unserved']);
    }

    public function test_replanning_the_same_day_gives_the_same_plan(): void
    {
        $this->createBus();
        $this->createBus();
        foreach ([[3, 2], [5, -3], [-4, 4], [7, 1], [-6, -2]] as [$north, $east]) {
            $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress($north, $east), [Worker::factory()->create(['status' => 'active'])]);
        }

        $this->plan();
        $first = TransportLeg::orderBy('leg_key')->get(['leg_key', 'vehicle_id', 'planned_pickup_time', 'planned_dropoff_time'])->toArray();
        $this->plan();
        $second = TransportLeg::orderBy('leg_key')->get(['leg_key', 'vehicle_id', 'planned_pickup_time', 'planned_dropoff_time'])->toArray();

        $this->assertSame($first, $second);
    }

    public function test_same_day_booking_is_added_without_moving_legs_that_are_about_to_start(): void
    {
        $today = '2026-11-25';
        Carbon::setTestNow(Carbon::parse($today.' 07:00:00'));
        $this->createBus();
        $this->createBus();
        $service = app(TransportPlanService::class);

        $early = Worker::factory()->create(['status' => 'active']);
        $this->createBooking($today, '09:00', '11:00', $this->createAddress(5), [$early]);
        $service->planDate($today);
        $published = TransportLeg::where('worker_id', $early->id)->where('type', 'outbound')->firstOrFail();

        // 07:30: the early trip is inside the freeze window, and a customer books for 11:00 today.
        Carbon::setTestNow(Carbon::parse($today.' 07:30:00'));
        $late = Worker::factory()->create(['status' => 'active']);
        $this->createBooking($today, '11:00', '13:00', $this->createAddress(-5, 3), [$late]);
        $plan = $service->planDate($today);

        $kept = TransportLeg::where('worker_id', $early->id)->where('type', 'outbound')->firstOrFail();
        $this->assertSame($published->vehicle_id, $kept->vehicle_id);
        $this->assertSame($published->planned_pickup_time, $kept->planned_pickup_time);
        $this->assertSame($published->planned_dropoff_time, $kept->planned_dropoff_time);

        $added = TransportLeg::where('worker_id', $late->id)->where('type', 'outbound')->firstOrFail();
        $this->assertSame('planned', $added->status);
        $this->assertGreaterThanOrEqual($this->minutes('08:15'), $this->minutes($added->planned_pickup_time));
        $this->assertSame(0, $plan->stats['legs_unserved']);
    }

    public function test_a_booking_made_too_late_to_reach_is_flagged(): void
    {
        $today = '2026-11-25';
        Carbon::setTestNow(Carbon::parse($today.' 08:45:00'));
        $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking($today, '09:00', '11:00', $this->createAddress(5), [$worker]);

        app(TransportPlanService::class)->planDate($today);

        $outbound = TransportLeg::where('type', 'outbound')->firstOrFail();
        $this->assertSame('unserved', $outbound->status);
        $this->assertSame('too_late', $outbound->unserved_reason);
        $this->assertSame('planned', TransportLeg::where('type', 'return')->value('status'));
    }

    public function test_a_busy_day_with_three_buses_and_forty_workers_is_fully_planned(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->createBus(12);
        }

        // Forty workers in teams and singles, spread over three districts around the depot,
        // with three start waves and durations of 2, 4 and 5 hours.
        $districts = [[6, 0], [0, 6], [-6, 0]];
        $waves = [['08:00', '10:00'], ['08:00', '12:00'], ['09:00', '14:00'], ['11:00', '13:00'], ['13:00', '17:00']];
        $sizes = [4, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 1, 2, 1, 4, 1, 2, 1, 3, 2];
        $this->assertSame(40, array_sum($sizes));

        foreach ($sizes as $index => $size) {
            [$start, $end] = $waves[$index % count($waves)];
            [$north, $east] = $districts[$index % count($districts)];
            $address = $this->createAddress($north + (($index * 37) % 7 - 3) * 0.4, $east + (($index * 53) % 7 - 3) * 0.4);
            $this->createBooking(self::DATE, $start, $end, $address, Worker::factory()->count($size)->create(['status' => 'active'])->all());
        }

        $startedAt = microtime(true);
        $plan = $this->plan();
        $seconds = microtime(true) - $startedAt;

        $this->assertSame(40, $plan->stats['workers']);
        $this->assertSame(80, $plan->stats['legs_total']);
        $this->assertSame(0, $plan->stats['legs_unserved'], 'Every worker must have a seat both ways.');
        $this->assertLessThanOrEqual(12, $plan->stats['peak_load']);
        $this->assertLessThanOrEqual(30, $plan->stats['max_wait_minutes']);
        $this->assertLessThan(20, $seconds, 'Planning a full day must stay fast enough to run on every booking change.');

        foreach (TransportLeg::where('type', 'outbound')->with('toBooking')->get() as $leg) {
            $this->assertLessThanOrEqual(
                $this->minutes($leg->toBooking->start_time) - 10,
                $this->minutes($leg->planned_dropoff_time),
            );
        }

        $this->assertPlanIsDrivable();
    }
}
