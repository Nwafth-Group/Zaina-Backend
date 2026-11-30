<?php

namespace Tests\Feature\Transport;

use App\Models\CustomerAddress;
use App\Models\DeparturePoint;
use App\Models\ServiceZone;
use App\Models\TransportLeg;
use App\Models\TransportPlan;
use App\Models\TransportTrip;
use App\Models\Vehicle;
use App\Models\Worker;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class TransportZonesTest extends TestCase
{
    use ActsAsAdmin;
    use BuildsTransportScenarios;
    use RefreshDatabase;

    private const DATE = '2026-12-01';

    private DeparturePoint $depot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['transport.separate_genders' => false]);
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->depot = $this->createDepot();
    }

    /**
     * A zone covering the area $fromNorth..$toNorth kilometres north of the company, with its own starting point.
     */
    private function zone(string $name, float $fromNorth, float $toNorth, bool $withPoint = true): ServiceZone
    {
        $south = self::DEPOT_LAT + $fromNorth / 111.0;
        $north = self::DEPOT_LAT + $toNorth / 111.0;
        $point = $withPoint ? DeparturePoint::create([
            'name' => 'نقطة '.$name,
            'address' => $name,
            'latitude' => ($south + $north) / 2,
            'longitude' => self::DEPOT_LNG,
        ]) : null;

        return ServiceZone::create([
            'name' => $name,
            'status' => 'active',
            'departure_point_id' => $point?->id,
            'polygon_coordinates' => [
                ['lat' => $south, 'lng' => self::DEPOT_LNG - 0.2],
                ['lat' => $south, 'lng' => self::DEPOT_LNG + 0.2],
                ['lat' => $north, 'lng' => self::DEPOT_LNG + 0.2],
                ['lat' => $north, 'lng' => self::DEPOT_LNG - 0.2],
            ],
        ]);
    }

    private function busOf(?ServiceZone $zone): Vehicle
    {
        $bus = $this->createBus();
        $bus->update(['service_zone_id' => $zone?->id]);

        return $bus;
    }

    private function addressIn(ServiceZone $zone, float $north): CustomerAddress
    {
        $address = $this->createAddress($north);
        $address->update(['service_zone_id' => $zone->id]);

        return $address;
    }

    private function worker(): Worker
    {
        return Worker::factory()->create(['status' => 'active']);
    }

    private function plan(): TransportPlan
    {
        return app(TransportPlanService::class)->planDate(self::DATE);
    }

    public function test_each_bus_only_serves_the_customers_of_its_zone(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $northBus = $this->busOf($north);
        $southBus = $this->busOf($south);

        $inNorth = [$this->worker(), $this->worker()];
        $inSouth = [$this->worker(), $this->worker()];
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($north, 5), [$inNorth[0]]);
        $this->createBooking(self::DATE, '09:00', '13:00', $this->addressIn($north, 8), [$inNorth[1]]);
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($south, -5), [$inSouth[0]]);
        $this->createBooking(self::DATE, '10:00', '13:00', $this->addressIn($south, -8), [$inSouth[1]]);

        $this->plan();

        $this->assertSame(0, TransportLeg::where('status', 'unserved')->count());
        $this->assertSame([$northBus->id], TransportLeg::whereIn('worker_id', collect($inNorth)->pluck('id'))->distinct()->pluck('vehicle_id')->all());
        $this->assertSame([$southBus->id], TransportLeg::whereIn('worker_id', collect($inSouth)->pluck('id'))->distinct()->pluck('vehicle_id')->all());
    }

    public function test_the_zone_of_an_address_is_found_from_its_position_when_it_was_not_saved(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $this->busOf($north);
        $southBus = $this->busOf($south);
        $worker = $this->worker();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(-6), [$worker]);

        $this->plan();

        $this->assertSame([$southBus->id], TransportLeg::where('worker_id', $worker->id)->distinct()->pluck('vehicle_id')->all());
    }

    public function test_a_bus_starts_from_and_returns_to_the_point_of_its_zone_and_workers_board_there(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $bus = $this->busOf($north);
        $worker = $this->worker();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($north, 9), [$worker]);

        $this->plan();

        $trips = TransportTrip::with('stops')->where('vehicle_id', $bus->id)->orderBy('sequence')->get();
        $this->assertCount(2, $trips);
        foreach ($trips as $trip) {
            $this->assertSame($north->departure_point_id, $trip->stops->first()->departure_point_id);
            $this->assertSame($north->departure_point_id, $trip->stops->last()->departure_point_id);
            $this->assertSame('depot', $trip->stops->first()->location_type);
        }
        // 7 km from the zone's point to the customer instead of 9 km from the company.
        $outbound = TransportLeg::where('worker_id', $worker->id)->where('type', 'outbound')->firstOrFail();
        $this->assertSame($north->departure_point_id, $outbound->pickupStop->departure_point_id);
        $this->assertPlanIsDrivable();
    }

    public function test_a_worker_with_a_gathering_point_of_their_own_keeps_it(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $this->busOf($north);
        $own = DeparturePoint::create(['name' => 'ميدان', 'address' => 'ميدان', 'latitude' => self::DEPOT_LAT + 4 / 111.0, 'longitude' => self::DEPOT_LNG + 0.01]);
        $worker = Worker::factory()->create(['status' => 'active', 'departure_point_id' => $own->id]);
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($north, 9), [$worker]);

        $this->plan();

        $outbound = TransportLeg::where('worker_id', $worker->id)->where('type', 'outbound')->firstOrFail();
        $this->assertSame('planned', $outbound->status);
        $this->assertSame($own->id, $outbound->pickupStop->departure_point_id);
    }

    public function test_a_zone_without_a_bus_is_reported_and_its_workers_wait_for_a_manual_solution(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $this->busOf($north);
        $worker = $this->worker();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($south, -5), [$worker]);

        $plan = $this->plan();

        $this->assertSame(2, TransportLeg::where('worker_id', $worker->id)->where('status', 'unserved')->where('unserved_reason', 'no_vehicle_in_zone')->count());
        $issue = collect($plan->issues)->firstWhere('code', 'zone_without_vehicle');
        $this->assertSame($south->id, $issue['zone_id']);
        $this->assertSame('الجنوب', $issue['zone_name']);
    }

    public function test_a_bus_without_a_zone_works_everywhere(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $this->busOf($north);
        $shared = $this->busOf(null);
        $worker = $this->worker();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($south, -5), [$worker]);

        $plan = $this->plan();

        $this->assertSame([$shared->id], TransportLeg::where('worker_id', $worker->id)->distinct()->pluck('vehicle_id')->all());
        $this->assertNull(collect($plan->issues)->firstWhere('code', 'zone_without_vehicle'));
    }

    public function test_a_dispatcher_can_lend_a_bus_to_another_zone_by_hand(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $northBus = $this->busOf($north);
        $worker = $this->worker();
        $booking = $this->createBooking(self::DATE, '09:00', '12:00', $this->addressIn($south, -5), [$worker]);
        $this->plan();
        $keys = TransportLeg::where('worker_id', $worker->id)->pluck('leg_key')->all();
        $this->assertCount(2, $keys);

        $result = app(TransportPlanService::class)->applyManualChange(self::DATE, $keys, 'vehicle', $northBus->id, 0);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, TransportLeg::where('worker_id', $worker->id)->where('status', 'planned')->where('vehicle_id', $northBus->id)->count());
        $this->assertNotNull($booking);
    }

    public function test_a_worker_booked_in_two_zones_on_one_day_is_reported(): void
    {
        $north = $this->zone('الشمال', 2, 12);
        $south = $this->zone('الجنوب', -12, -2);
        $this->busOf($north);
        $this->busOf($south);
        $worker = Worker::factory()->create(['status' => 'active', 'name' => 'هدى سمير']);
        $this->createBooking(self::DATE, '08:00', '10:00', $this->addressIn($north, 5), [$worker]);
        $this->createBooking(self::DATE, '14:00', '16:00', $this->addressIn($south, -5), [$worker]);

        $plan = $this->plan();

        $issue = collect($plan->issues)->firstWhere('code', 'worker_in_two_zones');
        $this->assertSame($worker->id, $issue['worker_id']);
        $this->assertSame('هدى سمير', $issue['worker_name']);
    }

    public function test_with_no_zones_set_up_everything_works_as_one_fleet(): void
    {
        $bus = $this->createBus();
        $worker = $this->worker();
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), [$worker]);

        $plan = $this->plan();

        $this->assertSame([], $plan->issues);
        $this->assertSame(2, TransportLeg::where('vehicle_id', $bus->id)->where('status', 'planned')->count());
        $this->assertSame($this->depot->id, TransportTrip::with('stops')->first()->stops->first()->departure_point_id);
    }

    public function test_the_zone_of_a_bus_and_the_point_of_a_zone_are_saved_from_the_portal(): void
    {
        $admin = $this->actingAsAdmin();
        foreach (['drivers.view', 'drivers.create', 'drivers.edit', 'transport_dispatch.view'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
            $admin->givePermissionTo($permission);
        }
        $north = $this->zone('الشمال', 2, 12, withPoint: false);

        $created = $this->postJson('/api/v1/admin/vehicles', ['name' => 'حافلة الشمال', 'capacity' => 12, 'status' => 'active', 'service_zone_id' => $north->id]);
        $created->assertSuccessful()->assertJsonPath('data.service_zone.name', 'الشمال');
        $this->assertSame($north->id, Vehicle::latest('id')->first()->service_zone_id);

        $this->getJson('/api/v1/admin/transport-plan?service_date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('data.vehicles.0.zone.name', 'الشمال');

        $this->postJson('/api/v1/admin/vehicles', ['name' => 'x', 'capacity' => 12, 'status' => 'active', 'service_zone_id' => 999999])
            ->assertStatus(422);

        Permission::findOrCreate('service_zones.edit', 'sanctum');
        $admin->givePermissionTo('service_zones.edit');
        $point = DeparturePoint::create(['name' => 'موقف الشمال', 'address' => 'x', 'latitude' => 30.1, 'longitude' => 31.2]);
        $this->putJson('/api/v1/admin/service-zones/'.$north->id, [
            'name' => 'الشمال',
            'status' => 'active',
            'polygon_coordinates' => $north->polygon_coordinates,
            'departure_point_id' => $point->id,
        ])->assertOk()->assertJsonPath('data.departure_point.name', 'موقف الشمال');
        $this->assertSame($point->id, $north->fresh()->departure_point_id);
    }
}
