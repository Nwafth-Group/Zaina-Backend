<?php

namespace App\Service\Transport;

use App\Models\Booking;
use App\Models\TransportLeg;
use App\Models\TransportLegOverride;
use App\Models\TransportPlan;
use App\Models\TransportSetting;
use App\Models\TransportTrip;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Shapes a stored transport plan for the admin portal.
 */
class TransportPlanReader
{
    /** @var array<string, int> leg key => extra minutes a dispatcher accepted */
    private array $overrides = [];

    /**
     * @return array<string, mixed>
     */
    public function forDate(string $date): array
    {
        $date = Carbon::parse($date)->toDateString();
        $plan = TransportPlan::whereDate('service_date', $date)->first();
        $planService = app(TransportPlanService::class);
        $this->overrides = TransportLegOverride::whereDate('service_date', $date)->pluck('allow_minutes', 'leg_key')->all();

        $legs = TransportLeg::with(['worker:id,name,phone_number,gender', 'fromBooking.customer', 'toBooking.customer', 'toBooking.visits'])
            ->whereDate('service_date', $date)
            ->orderBy('planned_pickup_time')
            ->orderBy('id')
            ->get();

        $trips = TransportTrip::with(['stops', 'driver:id,name,mobile'])
            ->whereDate('service_date', $date)
            ->orderBy('planned_start_time')
            ->get()
            ->groupBy('vehicle_id');

        $pickupsByStop = $legs->whereNotNull('pickup_stop_id')->groupBy('pickup_stop_id');
        $dropoffsByStop = $legs->whereNotNull('dropoff_stop_id')->groupBy('dropoff_stop_id');

        $vehicles = Vehicle::with(['driver:id,name,mobile', 'serviceZone:id,name'])
            ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('id', $trips->keys()))
            ->orderBy('id')
            ->get()
            ->map(fn (Vehicle $vehicle): array => [
                'id' => $vehicle->id,
                'name' => $vehicle->name,
                'plate' => $vehicle->plate,
                'type' => $vehicle->type,
                'capacity' => (int) $vehicle->capacity,
                'status' => $vehicle->status,
                'zone' => $vehicle->serviceZone ? ['id' => $vehicle->serviceZone->id, 'name' => $vehicle->serviceZone->name] : null,
                'driver' => $vehicle->driver ? [
                    'id' => $vehicle->driver->id,
                    'name' => $vehicle->driver->name,
                    'mobile' => $vehicle->driver->mobile,
                ] : null,
                'trips' => ($trips->get($vehicle->id) ?? collect())
                    ->map(fn (TransportTrip $trip): array => $this->trip($trip, $pickupsByStop, $dropoffsByStop))
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return [
            'service_date' => $date,
            'generated_at' => $plan?->generated_at?->toIso8601String(),
            'is_planned' => $plan !== null,
            'is_locked' => $planService->isDayLocked($date),
            'locks_at' => $planService->lockMoment($date)->toIso8601String(),
            'settings' => TransportSetting::current(),
            'summary' => $plan?->stats ?? [],
            'issues' => $plan?->issues ?? [],
            'rules' => [
                'target_wait_minutes' => (int) config('transport.target_wait_minutes'),
                'max_wait_minutes' => (int) config('transport.max_wait_minutes'),
                'min_passengers' => (int) config('transport.min_passengers', 4),
                'arrival_buffer_minutes' => (int) config('transport.arrival_buffer_minutes'),
                'freeze_minutes' => (int) config('transport.freeze_minutes'),
            ],
            'vehicles' => $vehicles,
            'external' => $legs->where('status', 'external')
                ->map(fn (TransportLeg $leg): array => $this->leg($leg))
                ->values()
                ->all(),
            'unserved' => $legs->where('status', 'unserved')
                ->map(fn (TransportLeg $leg): array => $this->leg($leg) + [
                    'reason' => $leg->unserved_reason,
                    'pickup_earliest' => $this->shortTime($leg->pickup_earliest),
                    'pickup_latest' => $this->shortTime($leg->pickup_latest),
                    'dropoff_latest' => $this->shortTime($leg->dropoff_latest),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int|string, Collection<int, TransportLeg>>  $pickupsByStop
     * @param  Collection<int|string, Collection<int, TransportLeg>>  $dropoffsByStop
     * @return array<string, mixed>
     */
    private function trip(TransportTrip $trip, Collection $pickupsByStop, Collection $dropoffsByStop): array
    {
        return [
            'id' => $trip->id,
            'sequence' => $trip->sequence,
            'status' => $trip->status,
            'planned_start_time' => $this->shortTime($trip->planned_start_time),
            'planned_end_time' => $this->shortTime($trip->planned_end_time),
            'max_load' => $trip->max_load,
            'below_minimum' => $trip->max_load > 0 && $trip->max_load < (int) config('transport.min_passengers', 4),
            'drive_minutes' => $trip->drive_minutes,
            'driver' => $trip->driver ? [
                'id' => $trip->driver->id,
                'name' => $trip->driver->name,
                'mobile' => $trip->driver->mobile,
            ] : null,
            'stops' => $trip->stops->map(fn ($stop): array => [
                'id' => $stop->id,
                'sequence' => $stop->sequence,
                'location_type' => $stop->location_type,
                'label' => $stop->label,
                'latitude' => $stop->latitude,
                'longitude' => $stop->longitude,
                'planned_arrival_time' => $this->shortTime($stop->planned_arrival_time),
                'planned_departure_time' => $this->shortTime($stop->planned_departure_time),
                'load_after' => $stop->load_after,
                'pickups' => ($pickupsByStop->get($stop->id) ?? collect())->map(fn (TransportLeg $leg): array => $this->leg($leg))->values()->all(),
                'dropoffs' => ($dropoffsByStop->get($stop->id) ?? collect())->map(fn (TransportLeg $leg): array => $this->leg($leg))->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function leg(TransportLeg $leg): array
    {
        $booking = $leg->type === TransportLeg::TYPE_OUTBOUND ? $leg->toBooking : $leg->fromBooking;
        $waited = null;
        if ($leg->type !== TransportLeg::TYPE_OUTBOUND && $leg->planned_pickup_time) {
            $waited = max(0, $this->minutes($leg->planned_pickup_time) - $this->minutes($leg->pickup_earliest));
        }

        return [
            'leg_id' => $leg->id,
            'leg_key' => $leg->leg_key,
            'manual_mode' => $leg->manual_mode,
            'allow_minutes' => $this->overrides[$leg->leg_key] ?? 0,
            'vehicle_id' => $leg->vehicle_id,
            'type' => $leg->type,
            'worker_id' => $leg->worker_id,
            'worker_name' => $leg->worker?->name,
            'worker_phone' => $leg->worker?->phone_number,
            'booking_id' => $booking?->id,
            'booking_ref' => $booking ? ($booking->booking_ref ?? ('BKG-'.$booking->id)) : null,
            'customer_name' => $this->customerName($booking),
            'next_booking_ref' => $leg->type === TransportLeg::TYPE_TRANSFER ? $leg->toBooking?->booking_ref : null,
            'planned_pickup_time' => $this->shortTime($leg->planned_pickup_time),
            'planned_dropoff_time' => $this->shortTime($leg->planned_dropoff_time),
            'wait_minutes' => $waited,
            'service_start' => $this->shortTime($leg->service_start),
            'service_end' => $this->shortTime($leg->service_end),
            'booked_start' => $this->shortTime($this->bookedStart($leg)),
        ];
    }

    /**
     * The start the customer booked, to show when a flexible-arrival booking was moved.
     */
    private function bookedStart(TransportLeg $leg): ?string
    {
        $booking = $leg->toBooking;
        if (! $booking) {
            return null;
        }

        $date = Carbon::parse($leg->service_date)->toDateString();
        $visit = $booking->visits->first(fn ($v) => Carbon::parse($v->visit_date)->toDateString() === $date);

        return $visit ? $visit->start_time : $booking->start_time;
    }

    private function customerName(?Booking $booking): ?string
    {
        $customer = $booking?->customer;
        if (! $customer) {
            return null;
        }

        return $customer->full_name
            ?? (trim(($customer->first_name ?? '').' '.($customer->last_name ?? '')) ?: null)
            ?? $customer->name;
    }

    private function shortTime(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    private function minutes(string $time): int
    {
        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }
}
