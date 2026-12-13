<?php

namespace Tests\Feature\Admin;

use App\Jobs\PlanTransportForDateJob;
use App\Models\TransportLeg;
use App\Models\TransportPlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Worker;
use App\Service\Admin\DailyOperationsService;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class TransportPlanApiTest extends TestCase
{
    use ActsAsAdmin;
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

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingAsAdminWith(array $permissions): User
    {
        $admin = $this->actingAsAdmin();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    public function test_plan_is_built_on_first_view_and_lists_buses_trips_stops_and_workers(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view']);
        $bus = $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active', 'name' => 'مريم إبراهيم']);
        $booking = $this->createBooking(self::DATE, '09:00', '13:00', $this->createAddress(5), [$worker]);

        $response = $this->getJson('/api/v1/admin/transport-plan?service_date='.self::DATE);

        $response->assertOk()
            ->assertJsonPath('data.service_date', self::DATE)
            ->assertJsonPath('data.is_planned', true)
            ->assertJsonPath('data.summary.legs_planned', 2)
            ->assertJsonPath('data.summary.legs_unserved', 0)
            ->assertJsonPath('data.rules.max_wait_minutes', 30)
            ->assertJsonPath('data.vehicles.0.id', $bus->id)
            ->assertJsonPath('data.vehicles.0.capacity', 12)
            ->assertJsonCount(2, 'data.vehicles.0.trips')
            ->assertJsonPath('data.vehicles.0.trips.0.stops.0.location_type', 'depot')
            ->assertJsonPath('data.vehicles.0.trips.0.stops.0.pickups.0.worker_name', 'مريم إبراهيم')
            ->assertJsonPath('data.vehicles.0.trips.0.stops.1.location_type', 'customer')
            ->assertJsonPath('data.vehicles.0.trips.0.stops.1.dropoffs.0.booking_id', $booking->id)
            ->assertJsonPath('data.vehicles.0.trips.1.stops.1.pickups.0.type', 'return')
            ->assertJsonCount(0, 'data.unserved');

        $this->assertSame(1, TransportPlan::count());
    }

    public function test_unserved_workers_are_listed_with_the_reason(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view']);
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);

        $this->getJson('/api/v1/admin/transport-plan?service_date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('data.issues.0.code', 'no_active_vehicles')
            ->assertJsonCount(2, 'data.unserved')
            ->assertJsonPath('data.unserved.0.reason', 'no_capacity')
            ->assertJsonPath('data.unserved.0.worker_id', $worker->id);
    }

    public function test_replan_picks_up_a_new_bus(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view', 'transport_dispatch.edit']);
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);
        app(TransportPlanService::class)->planDate(self::DATE);
        $this->assertSame(2, TransportLeg::where('status', 'unserved')->count());

        $this->createBus();

        $this->postJson('/api/v1/admin/transport-plan/replan', ['service_date' => self::DATE])
            ->assertOk()
            ->assertJsonPath('data.summary.legs_unserved', 0);
    }

    public function test_plan_endpoints_require_the_transport_permissions(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/transport-plan')->assertForbidden();
        $this->postJson('/api/v1/admin/transport-plan/replan', ['service_date' => self::DATE])->assertForbidden();
    }

    public function test_vehicles_can_be_managed(): void
    {
        Queue::fake();
        $this->actingAsAdminWith(['drivers.view', 'drivers.create', 'drivers.edit', 'drivers.delete']);

        $id = $this->postJson('/api/v1/admin/vehicles', [
            'name' => 'حافلة 1',
            'plate' => 'ق ص ر 1234',
            'capacity' => 12,
            'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.capacity', 12)->json('data.id');

        $this->getJson('/api/v1/admin/vehicles')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.counts.active', 1);

        $this->putJson("/api/v1/admin/vehicles/{$id}", [
            'name' => 'حافلة 1',
            'capacity' => 14,
            'status' => 'inactive',
        ])->assertOk()->assertJsonPath('data.capacity', 14)->assertJsonPath('data.status', 'inactive');

        $this->postJson('/api/v1/admin/vehicles', ['name' => '', 'capacity' => 0, 'status' => 'x'])
            ->assertStatus(422)
            ->assertJsonStructure(['params' => ['name', 'capacity', 'status']]);

        $this->deleteJson("/api/v1/admin/vehicles/{$id}")->assertOk();
        $this->assertSame(0, Vehicle::count());
        Queue::assertPushed(PlanTransportForDateJob::class);
    }

    public function test_booking_changes_queue_a_replan_for_the_affected_dates(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $worker = Worker::factory()->create(['status' => 'active']);
        $booking = $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);

        Queue::assertPushed(PlanTransportForDateJob::class, fn (PlanTransportForDateJob $job): bool => $job->date === self::DATE);

        $booking->update(['booking_date' => '2026-12-03']);

        Queue::assertPushed(PlanTransportForDateJob::class, fn (PlanTransportForDateJob $job): bool => $job->date === '2026-12-03');
    }

    public function test_past_bookings_do_not_queue_a_replan(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $worker = Worker::factory()->create(['status' => 'active']);
        $this->createBooking('2026-11-01', '09:00', '11:00', $this->createAddress(5), [$worker]);

        Queue::assertNothingPushed();
    }

    public function test_a_planned_bus_with_a_driver_counts_as_transport_for_starting_the_service(): void
    {
        $worker = Worker::factory()->create(['status' => 'active']);
        $booking = $this->createBooking(self::DATE, '09:00', '11:00', $this->createAddress(5), [$worker]);
        $operations = app(DailyOperationsService::class);

        $this->assertFalse($operations->hasDriverAssigned($booking, self::DATE));

        $this->createBus(12, withDriver: true);
        app(TransportPlanService::class)->planDate(self::DATE);

        $this->assertTrue($operations->hasDriverAssigned($booking, self::DATE));

        $dashboard = $operations->getDailyDashboard(self::DATE);
        $row = collect($dashboard['bookings'])->firstWhere('id', $booking->id);
        $this->assertTrue($row['can_start']);
        $this->assertNull($row['cannot_start_reason']);
    }
}
