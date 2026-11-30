<?php

namespace App\Observers;

use App\Jobs\PlanTransportForDateJob;
use App\Models\Booking;
use App\Models\BookingAssignment;
use App\Models\BookingVisit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Replans the buses whenever something that moves a worker changes:
 * a booking, one of its visits, or who is assigned to it.
 */
class TransportPlanningObserver
{
    private const BOOKING_FIELDS = ['booking_date', 'start_time', 'end_time', 'status', 'address_id', 'team_id', 'worker_id'];

    private const VISIT_FIELDS = ['visit_date', 'start_time', 'end_time', 'status'];

    public function saved(Model $model): void
    {
        if ($model instanceof Booking && ! $model->wasRecentlyCreated && ! $model->wasChanged(self::BOOKING_FIELDS)) {
            return;
        }
        if ($model instanceof BookingVisit && ! $model->wasRecentlyCreated && ! $model->wasChanged(self::VISIT_FIELDS)) {
            return;
        }

        $this->replan($model);
    }

    public function deleted(Model $model): void
    {
        $this->replan($model);
    }

    private function replan(Model $model): void
    {
        // Planning must never break the booking operation that triggered it.
        try {
            $today = Carbon::today()->toDateString();

            foreach ($this->affectedDates($model) as $date) {
                if ($date >= $today) {
                    $pending = PlanTransportForDateJob::dispatch($date);

                    // Without a queue worker the plan is rebuilt after the response is sent,
                    // so the person saving a booking never waits for it.
                    config('queue.default') === 'sync'
                        ? $pending->afterResponse()
                        : $pending->delay(now()->addSeconds((int) config('transport.replan_delay_seconds', 20)))->afterCommit();
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return array<int, string>
     */
    private function affectedDates(Model $model): array
    {
        $dates = [];

        if ($model instanceof BookingVisit) {
            $dates[] = $model->visit_date;
            $dates[] = $model->getOriginal('visit_date');
        } else {
            $booking = $model instanceof BookingAssignment ? $model->booking : $model;
            if ($booking instanceof Booking) {
                $dates[] = $booking->booking_date;
                $dates[] = $booking->getOriginal('booking_date');
                foreach ($booking->visits()->pluck('visit_date') as $visitDate) {
                    $dates[] = $visitDate;
                }
            }
        }

        $normalized = [];
        foreach (array_filter($dates) as $date) {
            $normalized[Carbon::parse($date)->toDateString()] = true;
        }

        return array_keys($normalized);
    }
}
