<?php

namespace Tests\Feature\Transport;

use App\Models\TransportLeg;
use App\Models\TransportTrip;
use App\Models\Worker;
use App\Service\Transport\TransportPlanReader;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class BalancedLoadsAndTeamPriorityTest extends TestCase
{
    use BuildsTransportScenarios;
    use RefreshDatabase;

    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        config(['transport.separate_genders' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->createDepot();
    }

    /**
     * @return array<int, Worker>
     */
    private function workers(int $count): array
    {
        return Worker::factory()->count($count)->create(['status' => 'active'])->all();
    }

    /**
     * Two teams (3 and 4) and eight single workers, all starting at 08:00 in the same district.
     *
     * @return array<int, int> passengers of each bus on the way out, smallest first
     */
    private function morningLoads(): array
    {
        $this->createBus(12);
        $this->createBus(12);
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(6, 0.3), $this->workers(3), team: true);
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(6.4, -0.3), $this->workers(4), team: true);
        foreach (range(0, 7) as $index) {
            $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(5.6 + $index * 0.15, ($index % 3 - 1) * 0.4), $this->workers(1));
        }

        app(TransportPlanService::class)->planDate(self::DATE);
        $this->assertSame(0, TransportLeg::where('status', 'unserved')->count());

        $loads = TransportLeg::where('type', 'outbound')->get()->groupBy('vehicle_id')->map->count()->values()->all();
        sort($loads);

        return $loads;
    }

    public function test_workers_are_spread_so_no_bus_runs_below_the_minimum(): void
    {
        $loads = $this->morningLoads();

        $this->assertCount(2, $loads);
        $this->assertSame(15, array_sum($loads));
        $this->assertGreaterThanOrEqual(4, $loads[0], 'No bus goes out with fewer passengers than the minimum.');
        $this->assertPlanIsDrivable();
    }

    /**
     * Two workers north and two south of the company at 08:00, with two buses free.
     *
     * @return array<int, int> passengers of each bus on the way out, smallest first
     */
    private function twoPairsInOppositeDirections(): array
    {
        $this->createBus(12);
        $this->createBus(12);
        foreach ([2, 2.3, -2, -2.3] as $north) {
            $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress($north), $this->workers(1));
        }

        app(TransportPlanService::class)->planDate(self::DATE);
        $this->assertSame(0, TransportLeg::where('status', 'unserved')->count());

        $loads = TransportLeg::where('type', 'outbound')->get()->groupBy('vehicle_id')->map->count()->values()->all();
        sort($loads);

        return $loads;
    }

    public function test_two_half_empty_runs_are_merged_into_one_that_reaches_the_minimum(): void
    {
        $this->assertSame([4], $this->twoPairsInOppositeDirections());
        $this->assertPlanIsDrivable();
    }

    public function test_without_a_minimum_each_pair_gets_a_bus_of_its_own(): void
    {
        config(['transport.min_passengers' => 0]);

        $this->assertSame([2, 2], $this->twoPairsInOppositeDirections());
    }

    public function test_a_team_is_never_split_to_even_out_the_buses(): void
    {
        $this->morningLoads();

        foreach (TransportLeg::where('type', 'outbound')->get()->groupBy('to_booking_id') as $legs) {
            $this->assertCount(1, $legs->pluck('vehicle_id')->unique());
        }
    }

    public function test_a_team_gets_the_seats_before_single_workers_leaving_at_the_same_time(): void
    {
        // One small bus, far customers: a single run is possible, and it has two seats.
        $this->createBus(2);
        $singles = $this->workers(2);
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(15, 0.2), [$singles[0]]);
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(15, -0.2), [$singles[1]]);
        $team = $this->workers(2);
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(15, 0), $team, team: true);

        app(TransportPlanService::class)->planDate(self::DATE);

        $served = TransportLeg::where('type', 'outbound')->where('status', 'planned')->pluck('worker_id')->sort()->values()->all();
        $this->assertSame(collect($team)->pluck('id')->sort()->values()->all(), $served);
    }

    public function test_a_worker_alone_still_gets_a_bus_and_the_run_is_marked_as_below_the_minimum(): void
    {
        $this->createBus(12);
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $this->workers(1));

        app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertSame(2, TransportLeg::where('status', 'planned')->count());
        $plan = app(TransportPlanReader::class)->forDate(self::DATE);
        $this->assertSame(4, $plan['rules']['min_passengers']);
        $this->assertTrue($plan['vehicles'][0]['trips'][0]['below_minimum']);
        $this->assertSame(1, TransportTrip::first()->max_load);
    }
}
