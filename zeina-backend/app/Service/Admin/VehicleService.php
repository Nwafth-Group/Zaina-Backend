<?php

namespace App\Service\Admin;

use App\Jobs\PlanTransportForDateJob;
use App\Models\TransportTrip;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;

class VehicleService
{
    public function getPaginated(array $filters, int $perPage = 15)
    {
        $query = Vehicle::with(['driver', 'serviceZone']);

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('plate', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('id')->paginate($perPage);
    }

    /**
     * @return array{all: int, active: int, inactive: int}
     */
    public function getCounts(): array
    {
        return [
            'all' => Vehicle::count(),
            'active' => Vehicle::where('status', 'active')->count(),
            'inactive' => Vehicle::where('status', 'inactive')->count(),
        ];
    }

    public function createVehicle(array $data): Vehicle
    {
        $vehicle = Vehicle::create([
            'name' => $data['name'],
            'plate' => $data['plate'] ?? null,
            'type' => $data['type'] ?? null,
            'capacity' => (int) ($data['capacity'] ?? config('transport.default_vehicle_capacity', 12)),
            'driver_id' => $data['driver_id'] ?? null,
            'status' => $data['status'],
            'notes' => $data['notes'] ?? null,
            'service_zone_id' => $data['service_zone_id'] ?? null,
        ]);

        $this->replanUpcomingDays();

        return $vehicle->load(['driver', 'serviceZone']);
    }

    public function updateVehicle(Vehicle $vehicle, array $data): Vehicle
    {
        $vehicle->update([
            'name' => $data['name'],
            'plate' => $data['plate'] ?? null,
            'type' => $data['type'] ?? null,
            'capacity' => (int) ($data['capacity'] ?? $vehicle->capacity),
            'driver_id' => $data['driver_id'] ?? null,
            'status' => $data['status'],
            'notes' => $data['notes'] ?? null,
            'service_zone_id' => $data['service_zone_id'] ?? null,
        ]);

        $this->replanUpcomingDays();

        return $vehicle->load(['driver', 'serviceZone']);
    }

    public function deleteVehicle(Vehicle $vehicle): bool
    {
        $deleted = (bool) $vehicle->delete();
        $this->replanUpcomingDays();

        return $deleted;
    }

    /**
     * The fleet changed, so every day that already has a plan needs a new one.
     */
    private function replanUpcomingDays(): void
    {
        $today = Carbon::today()->toDateString();

        $dates = TransportTrip::whereDate('service_date', '>=', $today)
            ->distinct()
            ->pluck('service_date')
            ->map(fn ($date): string => Carbon::parse($date)->toDateString())
            ->push($today)
            ->unique();

        foreach ($dates as $date) {
            PlanTransportForDateJob::dispatch($date);
        }
    }
}
