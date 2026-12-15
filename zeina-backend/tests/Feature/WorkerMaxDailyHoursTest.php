<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingAssignment;
use App\Models\CustomerAddress;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Models\Worker;
use App\Service\Booking\BookingScheduleConflictService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkerMaxDailyHoursTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_defaults_to_8_hours_and_blocks_exceeding_daily_limit(): void
    {
        $customer = User::factory()->create(['type' => 'customer', 'status' => 'active']);
        $address = CustomerAddress::factory()->create(['user_id' => $customer->id, 'latitude' => 30.05, 'longitude' => 31.33]);
        $service = Service::factory()->create(['status' => 'active']);

        $busyWorker = Worker::factory()->create(['status' => 'active', 'work_days' => Worker::ALL_DAYS]);
        $freeWorker = Worker::factory()->create(['status' => 'active', 'work_days' => Worker::ALL_DAYS]);

        $this->assertSame(8, (int) ($busyWorker->fresh()->max_daily_hours ?? 8));

        // 6-hour booking from 08:00 to 14:00
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'address_id' => $address->id,
            'worker_id' => $busyWorker->id,
            'booking_date' => '2026-12-20',
            'start_time' => '08:00:00',
            'end_time' => '14:00:00',
            'duration_minutes' => 360,
            'status' => 'Upcoming',
        ]);
        BookingAssignment::create([
            'booking_id' => $booking->id,
            'worker_id' => $busyWorker->id,
            'status' => 'active',
            'assigned_at' => now(),
        ]);

        $conflict = app(BookingScheduleConflictService::class);

        // Another 3-hour booking (15:00 - 18:00) => 6 + 3 = 9 > 8 hours -> busyWorker is blocked, freeWorker stays available
        $busyIds = $conflict->getBusyWorkerIdsForSlot([$busyWorker->id, $freeWorker->id], '2026-12-20', '15:00:00', '18:00:00', null, true, $address->id);
        $this->assertContains($busyWorker->id, $busyIds);
        $this->assertNotContains($freeWorker->id, $busyIds);
        $this->assertNotNull($conflict->checkWorkerConflict($busyWorker, '2026-12-20', '15:00:00', '18:00:00', null, true, $address->id));

        // 2-hour booking (15:00 - 17:00) => 6 + 2 = 8 <= 8 hours -> allowed
        $busyIdsFor2h = $conflict->getBusyWorkerIdsForSlot([$busyWorker->id], '2026-12-20', '15:00:00', '17:00:00', null, true, $address->id);
        $this->assertNotContains($busyWorker->id, $busyIdsFor2h);

        // Custom max_daily_hours = 10 allows the 3-hour booking (6 + 3 = 9 <= 10)
        $busyWorker->update(['max_daily_hours' => 10]);
        $busyIdsAfterUpdate = $conflict->getBusyWorkerIdsForSlot([$busyWorker->id], '2026-12-20', '15:00:00', '18:00:00', null, true, $address->id);
        $this->assertNotContains($busyWorker->id, $busyIdsAfterUpdate);
    }

    public function test_team_availability_respects_member_max_daily_hours(): void
    {
        $customer = User::factory()->create(['type' => 'customer', 'status' => 'active']);
        $address = CustomerAddress::factory()->create(['user_id' => $customer->id, 'latitude' => 30.05, 'longitude' => 31.33]);
        $service = Service::factory()->create(['status' => 'active']);
        $team = Team::create([
            'name_ar' => 'فريق الاختبار',
            'name_en' => 'Test Team',
            'code' => 'TEAM-TEST-1',
            'status' => 'active',
        ]);
        $worker = Worker::factory()->create(['status' => 'active', 'team_id' => $team->id, 'work_days' => Worker::ALL_DAYS, 'max_daily_hours' => 8]);

        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'address_id' => $address->id,
            'team_id' => $team->id,
            'booking_date' => '2026-12-20',
            'start_time' => '08:00:00',
            'end_time' => '14:00:00',
            'duration_minutes' => 360,
            'status' => 'Upcoming',
        ]);
        BookingAssignment::create([
            'booking_id' => $booking->id,
            'worker_id' => $worker->id,
            'status' => 'active',
            'assigned_at' => now(),
        ]);

        $conflict = app(BookingScheduleConflictService::class);
        $this->assertFalse($conflict->isTeamAvailable($team->fresh('workers'), '2026-12-20', '15:00:00', '18:00:00', null, $address->id));
        $this->assertTrue($conflict->isTeamAvailable($team->fresh('workers'), '2026-12-20', '15:00:00', '17:00:00', null, $address->id));
    }
}
