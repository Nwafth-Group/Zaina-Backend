<?php

namespace App\Service\Booking;

use App\Models\Booking;
use App\Models\BookingAssignment;
use App\Models\CustomerAddress;
use App\Models\Service;
use App\Models\Team;
use App\Models\Worker;
use App\Service\Transport\TravelTimeEstimator;
use Carbon\Carbon;

class BookingScheduleConflictService
{
    public function __construct(private TravelTimeEstimator $travel) {}

    /**
     * Minutes a worker needs between the end of one booking and the start of the next:
     * the drive between the two addresses plus the time to board and to arrive early.
     * Nothing is needed when both bookings are at the same address.
     */
    public function requiredGapMinutes(?CustomerAddress $from, ?CustomerAddress $to): int
    {
        if (! $from || ! $to
            || $from->latitude === null || $from->longitude === null
            || $to->latitude === null || $to->longitude === null) {
            return (int) config('transport.unknown_location_gap_minutes', 60);
        }

        if ($from->id === $to->id) {
            return 0;
        }

        $drive = $this->travel->minutesBetween(
            (float) $from->latitude,
            (float) $from->longitude,
            (float) $to->latitude,
            (float) $to->longitude,
        );
        if ($drive === 0) {
            return 0;
        }

        return $drive
            + (int) config('transport.stop_service_minutes', 3)
            + (int) config('transport.arrival_buffer_minutes', 10);
    }

    /**
     * Check if a worker has any schedule conflict (direct overlap, or not enough time
     * to travel from or to a neighbouring booking) for a given date and time window.
     *
     * @return string|null Localized error message if conflict exists, null if available.
     */
    public function checkWorkerConflict(
        Worker $worker,
        string $date,
        string $startTime,
        string $endTime,
        ?int $excludeBookingId = null,
        bool $enforceBuffer = true,
        ?int $addressId = null
    ): ?string {
        if ($worker->status !== 'active') {
            return __('validation.booking_conflict.worker_inactive', ['name' => $worker->name]);
        }

        if (!$worker->isWorkingOnDate($date)) {
            $isAr = app()->getLocale() === 'ar';
            return $isAr
                ? "العامل «{$worker->name}» في يوم إجازة أسبوعية بتاريخ هذا الحجز."
                : "Worker \"{$worker->name}\" is on weekly vacation on the booking date.";
        }

        $conflicts = $this->conflictsByWorker([$worker->id], $date, $startTime, $endTime, $excludeBookingId, $enforceBuffer, $addressId);

        if (! isset($conflicts[$worker->id])) {
            return null;
        }

        if ($conflicts[$worker->id] === 'overlap') {
            return __('validation.booking_conflict.direct_overlap', ['name' => $worker->name]);
        }

        if ($conflicts[$worker->id] === 'daily_hours') {
            $maxHours = (int) ($worker->max_daily_hours ?? 8);
            $isAr = app()->getLocale() === 'ar';
            return $isAr
                ? "العامل «{$worker->name}» سيتجاوز الحد الأقصى لساعات العمل اليومية ({$maxHours} ساعات)."
                : "Worker \"{$worker->name}\" would exceed the maximum daily working hours ({$maxHours} hours).";
        }

        return __('validation.booking_conflict.transition_gap_60min', ['name' => $worker->name]);
    }

    /**
     * Get busy worker IDs from a list of candidates for a specific slot.
     * Enforces direct overlap and the travel time to and from neighbouring bookings.
     *
     * @param int[] $workerIds
     * @return int[]
     */
    public function getBusyWorkerIdsForSlot(
        array $workerIds,
        string $date,
        string $startTime,
        string $endTime,
        ?int $excludeBookingId = null,
        bool $enforceBuffer = true,
        ?int $addressId = null
    ): array {
        if (empty($workerIds)) {
            return [];
        }

        $busyWorkerIds = array_keys(
            $this->conflictsByWorker($workerIds, $date, $startTime, $endTime, $excludeBookingId, $enforceBuffer, $addressId)
        );

        // Check if any candidate worker has a weekly vacation / day off on this date
        $vacationWorkerIds = Worker::whereIn('id', $workerIds)
            ->get()
            ->filter(fn($w) => !$w->isWorkingOnDate($date))
            ->pluck('id')
            ->toArray();

        return array_values(array_unique(array_merge($busyWorkerIds, $vacationWorkerIds)));
    }

    /**
     * Workers that cannot take the slot, with the reason: 'overlap' or 'gap'.
     *
     * @param  int[]  $workerIds
     * @return array<int, string>
     */
    private function conflictsByWorker(
        array $workerIds,
        string $date,
        string $startTime,
        string $endTime,
        ?int $excludeBookingId,
        bool $enforceBuffer,
        ?int $addressId
    ): array {
        $newStart = Carbon::parse("{$date} {$startTime}");
        $newEnd = Carbon::parse("{$date} {$endTime}");
        $newAddress = $this->resolveAddress($addressId, $excludeBookingId);

        $assignments = BookingAssignment::whereIn('worker_id', $workerIds)
            ->where('status', 'active')
            ->whereHas('booking', function ($q) use ($date, $excludeBookingId) {
                $q->where('booking_date', $date)
                    ->whereIn('status', ['Upcoming', 'inService']);
                if ($excludeBookingId) {
                    $q->where('id', '!=', $excludeBookingId);
                }
            })
            ->with('booking.address')
            ->get();

        $conflicts = [];
        $bookedMinutes = [];
        foreach ($assignments as $assignment) {
            $b = $assignment->booking;
            if (!$b || ($conflicts[$assignment->worker_id] ?? null) === 'overlap') {
                continue;
            }

            $existingStart = Carbon::parse("{$date} {$b->start_time}");
            $existingEnd = Carbon::parse("{$date} {$b->end_time}");
            $bookedMinutes[$assignment->worker_id] = ($bookedMinutes[$assignment->worker_id] ?? 0) + $existingStart->diffInMinutes($existingEnd);

            // 1. Direct overlap: existingStart < newEnd && existingEnd > newStart
            if ($existingStart->lt($newEnd) && $existingEnd->gt($newStart)) {
                $conflicts[$assignment->worker_id] = 'overlap';

                continue;
            }

            if (! $enforceBuffer) {
                continue;
            }

            // 2. Enough time to travel between the two addresses, in the direction the worker moves
            if ($existingEnd->lte($newStart)) {
                $gap = $existingEnd->diffInMinutes($newStart);
                $needed = $this->requiredGapMinutes($b->address, $newAddress);
            } else {
                $gap = $newEnd->diffInMinutes($existingStart);
                $needed = $this->requiredGapMinutes($newAddress, $b->address);
            }

            if ($gap < $needed) {
                $conflicts[$assignment->worker_id] = 'gap';
            }
        }

        $newMinutes = $newStart->diffInMinutes($newEnd);
        $maxHoursByWorker = Worker::whereIn('id', $workerIds)->pluck('max_daily_hours', 'id');
        foreach ($workerIds as $workerId) {
            if (isset($conflicts[$workerId])) {
                continue;
            }
            $maxHours = (int) ($maxHoursByWorker->get($workerId) ?? 8);
            if ($maxHours > 0 && (($bookedMinutes[$workerId] ?? 0) + $newMinutes) > ($maxHours * 60)) {
                $conflicts[$workerId] = 'daily_hours';
            }
        }

        return $conflicts;
    }

    /**
     * The address of the slot being checked: given directly, or taken from the booking being edited.
     */
    private function resolveAddress(?int $addressId, ?int $bookingId): ?CustomerAddress
    {
        if ($addressId) {
            return CustomerAddress::find($addressId);
        }

        return $bookingId ? Booking::with('address')->find($bookingId)?->address : null;
    }

    /**
     * Check if a specific team is fully available for a slot.
     * All workers of the team must pass the individual conflict and travel-time checks.
     */
    public function isTeamAvailable(
        Team $team,
        string $date,
        string $startTime,
        string $endTime,
        ?int $excludeBookingId = null,
        ?int $addressId = null
    ): bool {
        if ($team->status !== 'active') {
            return false;
        }

        $workers = $team->workers;
        if ($workers->isEmpty()) {
            return false;
        }

        $workerIds = $workers->pluck('id')->toArray();
        $busyIds = $this->getBusyWorkerIdsForSlot($workerIds, $date, $startTime, $endTime, $excludeBookingId, true, $addressId);

        return empty($busyIds);
    }

    /**
     * Find an available active team for a service at a specific date and time.
     */
    public function getAvailableTeamForService(
        Service $service,
        string $date,
        string $startTime,
        string $endTime,
        ?int $excludeBookingId = null
    ): ?Team {
        $teams = $service->teams()->where('status', 'active')->with('workers')->get();

        foreach ($teams as $team) {
            if ($this->isTeamAvailable($team, $date, $startTime, $endTime, $excludeBookingId)) {
                return $team;
            }
        }

        return null;
    }
}
