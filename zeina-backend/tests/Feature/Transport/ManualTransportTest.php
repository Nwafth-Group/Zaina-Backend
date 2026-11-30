<?php

namespace Tests\Feature\Transport;

use App\Models\DeparturePoint;
use App\Models\Team;
use App\Models\TransportLeg;
use App\Models\TransportLegOverride;
use App\Models\TransportTripStop;
use App\Models\Vehicle;
use App\Models\Worker;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class ManualTransportTest extends TestCase
{
    use ActsAsAdmin;
    use BuildsTransportScenarios;
    use RefreshDatabase;

    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->createDepot();
    }

    private function worker(?int $pointId = null): Worker
    {
        return Worker::factory()->create(['status' => 'active', 'gender' => 'female', 'departure_point_id' => $pointId]);
    }

    private function service(): TransportPlanService
    {
        return app(TransportPlanService::class);
    }

    /**
     * One bus, two bookings at opposite ends of the city at 08:00: the second worker gets no bus.
     *
     * @return array{0: Vehicle, 1: Worker, 2: Worker}
     */
    private function dayWithOneWorkerLeftBehind(): array
    {
        $bus = $this->createBus();
        $served = $this->worker();
        $left = $this->worker();
        $this->createBooking(self::DATE, '08:00', '12:00', $this->createAddress(0, 6), [$served]);
        $this->createBooking(self::DATE, '08:00', '12:30', $this->createAddress(0, -6), [$left]);
        $this->service()->planDate(self::DATE);

        if (TransportLeg::where('worker_id', $left->id)->where('type', 'outbound')->value('status') === 'planned') {
            [$served, $left] = [$left, $served];
        }
        $this->assertSame('unserved', TransportLeg::where('worker_id', $left->id)->where('type', 'outbound')->value('status'));
        $this->assertSame('planned', TransportLeg::where('worker_id', $served->id)->where('type', 'outbound')->value('status'));

        return [$bus, $served, $left];
    }

    private function key(Worker $worker, string $type): string
    {
        return TransportLeg::where('worker_id', $worker->id)->where('type', $type)->value('leg_key');
    }

    public function test_a_team_boards_at_the_teams_own_gathering_point(): void
    {
        $this->createBus();
        $teamPoint = DeparturePoint::create(['name' => 'تجمع الفريق', 'address' => 'x', 'latitude' => self::DEPOT_LAT + 2 / 111, 'longitude' => self::DEPOT_LNG]);
        $other = DeparturePoint::create(['name' => 'تجمع آخر', 'address' => 'y', 'latitude' => self::DEPOT_LAT - 2 / 111, 'longitude' => self::DEPOT_LNG]);
        $team = Team::create(['name_ar' => 'فريق', 'name_en' => 'Team', 'code' => 'T-1', 'status' => 'active', 'departure_point_id' => $teamPoint->id]);
        // The members' own points disagree with each other and with the team: the team's point wins.
        $members = [$this->worker($other->id), $this->worker(), $this->worker($other->id)];
        $booking = $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $members, team: true);
        $booking->update(['team_id' => $team->id]);

        $plan = $this->service()->planDate(self::DATE);

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $this->assertNull(collect($plan->issues)->firstWhere('code', 'team_mixed_points'));
        $boarding = TransportLeg::where('type', 'outbound')->pluck('pickup_stop_id')->unique();
        $returning = TransportLeg::where('type', 'return')->pluck('dropoff_stop_id')->unique();
        $this->assertCount(1, $boarding);
        $this->assertCount(1, $returning);
        $this->assertSame($teamPoint->id, TransportTripStop::find($boarding->first())->departure_point_id);
        $this->assertSame($teamPoint->id, TransportTripStop::find($returning->first())->departure_point_id);
    }

    public function test_a_worker_left_behind_can_be_placed_on_a_bus_by_accepting_a_delay(): void
    {
        [$bus, $served, $left] = $this->dayWithOneWorkerLeftBehind();
        $servedBefore = TransportLeg::where('worker_id', $served->id)->orderBy('type')->get(['type', 'vehicle_id', 'planned_pickup_time', 'planned_dropoff_time', 'status'])->toArray();
        $key = $this->key($left, 'outbound');

        // Without accepting a delay the bus still cannot make it, and nothing is saved.
        $refused = $this->service()->applyManualChange(self::DATE, [$key], 'vehicle', $bus->id, 0);
        $this->assertFalse($refused['ok']);
        $this->assertSame('does_not_fit', $refused['reason']);
        $this->assertSame(0, TransportLegOverride::count());

        // Accepting an arrival up to 60 minutes late makes it fit.
        $preview = $this->service()->previewManualChange(self::DATE, [$key], 'vehicle', $bus->id, 60);
        $this->assertTrue($preview['ok']);
        $this->assertSame([], $preview['newly_unserved']);
        $this->assertNotNull($preview['legs'][0]['planned_dropoff_time']);
        $this->assertSame(0, TransportLegOverride::count(), 'A preview stores nothing.');

        $this->assertTrue($this->service()->applyManualChange(self::DATE, [$key], 'vehicle', $bus->id, 60)['ok']);

        $leg = TransportLeg::where('leg_key', $key)->firstOrFail();
        $this->assertSame('planned', $leg->status);
        $this->assertSame('vehicle', $leg->manual_mode);
        $this->assertSame($bus->id, $leg->vehicle_id);
        $this->assertGreaterThan($this->minutes('07:50'), $this->minutes($leg->planned_dropoff_time), 'Late, as accepted.');
        $this->assertLessThanOrEqual($this->minutes('08:50'), $this->minutes($leg->planned_dropoff_time));

        // The worker who already had a seat keeps exactly the same ride.
        $servedAfter = TransportLeg::where('worker_id', $served->id)->orderBy('type')->get(['type', 'vehicle_id', 'planned_pickup_time', 'planned_dropoff_time', 'status'])->toArray();
        $this->assertSame($servedBefore, $servedAfter);
        $this->assertPlanIsDrivable();

        // The decision survives every later replan.
        $this->service()->planDate(self::DATE);
        $this->assertSame('planned', TransportLeg::where('leg_key', $key)->value('status'));
        $this->assertSame('vehicle', TransportLeg::where('leg_key', $key)->value('manual_mode'));
    }

    public function test_a_manual_change_that_takes_somebody_elses_seat_is_refused(): void
    {
        $small = $this->createBus(1);
        $first = $this->worker();
        $second = $this->worker();
        $address = $this->createAddress(4);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$first]);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$second]);
        $this->service()->planDate(self::DATE);

        // The one-seat bus does two runs; shrink the window so only one worker can make it on time.
        config(['transport.max_early_arrival_minutes' => 5]);
        $this->service()->planDate(self::DATE);
        $leftKey = TransportLeg::where('type', 'outbound')->where('status', 'unserved')->value('leg_key');
        $this->assertNotNull($leftKey);

        $result = $this->service()->applyManualChange(self::DATE, [$leftKey], 'vehicle', $small->id, 0);

        $this->assertFalse($result['ok']);
        $this->assertContains($result['reason'], ['does_not_fit', 'others_lose_transport']);
        $this->assertSame(0, TransportLegOverride::count());
        $this->assertSame(1, TransportLeg::where('type', 'outbound')->where('status', 'planned')->count());
    }

    public function test_a_leg_can_be_marked_as_arranged_outside_the_buses_and_given_back(): void
    {
        [, , $left] = $this->dayWithOneWorkerLeftBehind();
        $key = $this->key($left, 'outbound');
        $unservedBefore = TransportLeg::where('status', 'unserved')->count();

        $this->assertTrue($this->service()->applyManualChange(self::DATE, [$key], 'external', null, 0, 'تاكسي')['ok']);

        $leg = TransportLeg::where('leg_key', $key)->firstOrFail();
        $this->assertSame('external', $leg->status);
        $this->assertNull($leg->vehicle_id);
        $this->assertSame($unservedBefore - 1, TransportLeg::where('status', 'unserved')->count());
        $this->assertSame(1, $this->service()->planDate(self::DATE)->stats['legs_external']);

        $this->service()->removeManualChange(self::DATE, [$key]);

        $this->assertSame('unserved', TransportLeg::where('leg_key', $key)->value('status'));
        $this->assertSame(0, TransportLegOverride::count());
    }

    public function test_placing_one_member_of_a_team_places_the_whole_team(): void
    {
        $busA = $this->createBus();
        $busB = $this->createBus();
        $team = [$this->worker(), $this->worker(), $this->worker()];
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $team, team: true);
        $this->service()->planDate(self::DATE);
        $current = TransportLeg::where('type', 'outbound')->value('vehicle_id');
        $target = $current === $busA->id ? $busB->id : $busA->id;

        $result = $this->service()->applyManualChange(self::DATE, [$this->key($team[0], 'outbound')], 'vehicle', $target, 0);

        $this->assertTrue($result['ok']);
        $this->assertCount(3, $result['leg_keys']);
        $this->assertSame([$target], TransportLeg::where('type', 'outbound')->pluck('vehicle_id')->unique()->values()->all());
        $this->assertSame(3, TransportLegOverride::count());
    }

    public function test_manual_changes_through_the_api(): void
    {
        $admin = $this->actingAsAdmin();
        foreach (['transport_dispatch.view', 'transport_dispatch.edit'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $admin->givePermissionTo(['transport_dispatch.view', 'transport_dispatch.edit']);
        [$bus, , $left] = $this->dayWithOneWorkerLeftBehind();
        $key = $this->key($left, 'outbound');
        $payload = ['service_date' => self::DATE, 'leg_key' => $key, 'mode' => 'vehicle', 'vehicle_id' => $bus->id];

        $this->postJson('/api/v1/admin/transport-plan/manual', $payload)
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'does_not_fit');

        $this->postJson('/api/v1/admin/transport-plan/manual/preview', $payload + ['allow_minutes' => 60])
            ->assertOk()
            ->assertJsonPath('data.ok', true);

        $response = $this->postJson('/api/v1/admin/transport-plan/manual', $payload + ['allow_minutes' => 60])->assertOk();
        $saved = collect($response->json('data.vehicles.0.trips'))->flatMap(fn ($trip) => $trip['stops'])->flatMap(fn ($stop) => $stop['pickups'])->firstWhere('leg_key', $key);
        $this->assertSame('vehicle', $saved['manual_mode']);
        $this->assertSame(60, $saved['allow_minutes']);

        $this->deleteJson('/api/v1/admin/transport-plan/manual', ['service_date' => self::DATE, 'leg_key' => $key])->assertOk();
        $this->assertSame(0, TransportLegOverride::count());

        $this->postJson('/api/v1/admin/transport-plan/manual', ['service_date' => self::DATE, 'leg_key' => $key, 'mode' => 'vehicle'])
            ->assertStatus(422);
    }

    public function test_manual_changes_need_the_edit_permission(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/transport-plan/manual', [])->assertForbidden();
        $this->postJson('/api/v1/admin/transport-plan/manual/preview', [])->assertForbidden();
        $this->deleteJson('/api/v1/admin/transport-plan/manual', [])->assertForbidden();
    }
}
