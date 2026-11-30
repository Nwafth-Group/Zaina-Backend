<?php

namespace Tests\Feature\Transport;

use App\Models\Service;
use App\Models\ServiceRule;
use App\Models\TransportLeg;
use App\Models\TransportSetting;
use App\Models\Worker;
use App\Service\Booking\BookingLeadTimeRule;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class BookingWindowAndLockTest extends TestCase
{
    use ActsAsAdmin;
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

    private function now(string $time): Carbon
    {
        return Carbon::parse($time, 'Africa/Cairo');
    }

    private function serviceWithRules(array $rules = []): Service
    {
        $service = Service::factory()->create();
        ServiceRule::factory()->create(array_merge([
            'service_id' => $service->id,
            'allow_same_day' => true,
            'same_day_lead_time_hours' => 3,
            'same_day_cutoff_time' => null,
        ], $rules));

        return $service->fresh();
    }

    public function test_a_booking_must_be_made_twenty_four_hours_before_it_starts(): void
    {
        $rule = app(BookingLeadTimeRule::class);
        $service = $this->serviceWithRules();
        $now = $this->now('2026-11-25 10:00');

        $this->assertNotNull($rule->violation($service, ['2026-11-26'], '09:00', $now));
        $this->assertNull($rule->violation($service, ['2026-11-26'], '10:00', $now));
        $this->assertNull($rule->violation($service, ['2026-11-27'], '08:00', $now));
        // One date too close is enough to refuse a booking of several days.
        $this->assertNotNull($rule->violation($service, ['2026-11-27', '2026-11-26'], '09:00', $now));
    }

    public function test_the_lead_time_is_a_setting_and_zero_turns_it_off(): void
    {
        $rule = app(BookingLeadTimeRule::class);
        $service = $this->serviceWithRules();
        $now = $this->now('2026-11-25 10:00');

        TransportSetting::store([TransportSetting::BOOKING_MIN_LEAD_HOURS => 20]);
        $this->assertNull($rule->violation($service, ['2026-11-26'], '09:00', $now));
        $this->assertNotNull($rule->violation($service, ['2026-11-26'], '00:30', $now));

        TransportSetting::store([TransportSetting::BOOKING_MIN_LEAD_HOURS => 0]);
        $this->assertNull($rule->violation($service, ['2026-11-26'], '00:30', $now));
    }

    public function test_a_same_day_booking_starts_three_hours_after_the_closing_time(): void
    {
        $rule = app(BookingLeadTimeRule::class);
        $service = $this->serviceWithRules(['same_day_cutoff_time' => '12:00']);
        $now = $this->now('2026-11-25 10:00');

        $this->assertNotNull($rule->violation($service, ['2026-11-25'], '14:30', $now));
        $this->assertNull($rule->violation($service, ['2026-11-25'], '15:00', $now));
    }

    public function test_same_day_bookings_without_a_closing_time_are_left_to_the_service_rules(): void
    {
        $service = $this->serviceWithRules();

        $this->assertNull(app(BookingLeadTimeRule::class)->violation($service, ['2026-11-25'], '13:30', $this->now('2026-11-25 10:00')));
    }

    public function test_the_plan_is_locked_at_the_lock_time_of_the_day_before(): void
    {
        $service = app(TransportPlanService::class);

        $this->assertSame('2026-11-30 18:00', $service->lockMoment(self::DATE)->format('Y-m-d H:i'));
        $this->assertFalse($service->isDayLocked(self::DATE, Carbon::parse('2026-11-30 17:59')));
        $this->assertTrue($service->isDayLocked(self::DATE, Carbon::parse('2026-11-30 18:00')));

        TransportSetting::store([TransportSetting::PLAN_LOCK_TIME => '21:30']);
        $this->assertFalse($service->isDayLocked(self::DATE, Carbon::parse('2026-11-30 18:00')));
    }

    public function test_a_booking_added_after_the_lock_does_not_move_anyone_already_planned(): void
    {
        $this->createBus();
        $this->createBus();
        $workers = Worker::factory()->count(4)->create(['status' => 'active']);
        $this->createBooking(self::DATE, '09:00', '13:00', $this->createAddress(5), [$workers[0]]);
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(6, 2), [$workers[1]]);
        $this->createBooking(self::DATE, '10:00', '14:00', $this->createAddress(-4), [$workers[2]]);

        $service = app(TransportPlanService::class);
        $service->planDate(self::DATE);
        $snapshot = fn () => TransportLeg::whereDate('service_date', self::DATE)
            ->whereIn('worker_id', $workers->take(3)->pluck('id'))
            ->orderBy('worker_id')->orderBy('type')
            ->get()
            ->map(fn (TransportLeg $leg): array => [$leg->status, $leg->vehicle_id, $this->minutes($leg->planned_pickup_time), $this->minutes($leg->planned_dropoff_time)])
            ->all();
        $before = $snapshot();
        $this->assertCount(6, $before);

        Carbon::setTestNow(Carbon::parse('2026-11-30 19:00:00'));
        $this->createBooking(self::DATE, '09:30', '12:30', $this->createAddress(5, 1), [$workers[3]]);
        $service->planDate(self::DATE);

        foreach ($snapshot() as $index => [$status, $vehicleId, $pickedAt, $droppedAt]) {
            $this->assertSame('planned', $status);
            $this->assertSame($before[$index][1], $vehicleId);
            // Nobody leaves earlier than announced, and nobody slips by more than the tolerance.
            $this->assertEqualsWithDelta($before[$index][2] + 2.5, $pickedAt + 0.0, 2.5);
            $this->assertEqualsWithDelta($before[$index][3] + 2.5, $droppedAt + 0.0, 2.5);
        }
        $this->assertSame(2, TransportLeg::whereDate('service_date', self::DATE)->where('worker_id', $workers[3]->id)->where('status', 'planned')->count());
        $this->assertPlanIsDrivable();
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingAsAdminWith(array $permissions): void
    {
        $admin = $this->actingAsAdmin();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $admin->givePermissionTo($permissions);
    }

    public function test_settings_are_read_and_saved_from_the_portal(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view', 'transport_dispatch.edit']);

        $this->getJson('/api/v1/admin/transport-plan/settings')
            ->assertOk()
            ->assertJsonPath('data.booking_min_lead_hours', 24)
            ->assertJsonPath('data.plan_lock_time', '18:00');

        $this->putJson('/api/v1/admin/transport-plan/settings', ['booking_min_lead_hours' => 36, 'plan_lock_time' => '20:30'])
            ->assertOk()
            ->assertJsonPath('data.booking_min_lead_hours', 36)
            ->assertJsonPath('data.plan_lock_time', '20:30');

        $this->getJson('/api/v1/admin/transport-plan?service_date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('data.is_locked', false)
            ->assertJsonPath('data.settings.plan_lock_time', '20:30');
    }

    public function test_settings_are_validated_and_need_the_edit_permission(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view']);
        $this->putJson('/api/v1/admin/transport-plan/settings', ['booking_min_lead_hours' => 24, 'plan_lock_time' => '18:00'])
            ->assertForbidden();

        $this->actingAsAdminWith(['transport_dispatch.view', 'transport_dispatch.edit']);
        $this->putJson('/api/v1/admin/transport-plan/settings', ['booking_min_lead_hours' => 500, 'plan_lock_time' => '25:00'])
            ->assertStatus(422);
        $this->assertSame(24, TransportSetting::current()[TransportSetting::BOOKING_MIN_LEAD_HOURS]);
    }

    public function test_drivers_and_workers_sheets_are_exported_from_the_plan(): void
    {
        $this->actingAsAdminWith(['transport_dispatch.view']);
        $bus = $this->createBus();
        $worker = Worker::factory()->create(['status' => 'active', 'name' => 'مريم إبراهيم']);
        $this->createBooking(self::DATE, '09:00', '13:00', $this->createAddress(5), [$worker]);
        app(TransportPlanService::class)->planDate(self::DATE);

        $drivers = $this->get('/api/v1/admin/transport-plan/export/drivers?service_date='.self::DATE);
        $drivers->assertOk();
        $this->assertStringContainsString('transport_drivers_'.self::DATE.'.xls', $drivers->headers->get('Content-Disposition'));
        $content = $drivers->streamedContent();
        $this->assertStringContainsString('مريم إبراهيم', $content);
        $this->assertStringContainsString(e($bus->name), $content);

        $workers = $this->get('/api/v1/admin/transport-plan/export/workers?service_date='.self::DATE);
        $workers->assertOk();
        $content = $workers->streamedContent();
        $this->assertStringContainsString('مريم إبراهيم', $content);
        $this->assertStringContainsString('ذهاب إلى العميل', $content);
        $this->assertStringContainsString('عودة', $content);
        $this->assertStringContainsString('09:00 AM - 01:00 PM', $content);
    }
}
