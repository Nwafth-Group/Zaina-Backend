<?php

namespace App\Http\Resources\Api\V1\Vehicle;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VehicleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'plate' => $this->plate,
            'type' => $this->type,
            'capacity' => (int) $this->capacity,
            'status' => $this->status,
            'notes' => $this->notes,
            'driver_id' => $this->driver_id,
            'driver' => $this->driver ? [
                'id' => $this->driver->id,
                'name' => $this->driver->name,
                'mobile' => $this->driver->mobile,
            ] : null,
            'service_zone_id' => $this->service_zone_id,
            'service_zone' => $this->serviceZone ? [
                'id' => $this->serviceZone->id,
                'name' => $this->serviceZone->name,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
