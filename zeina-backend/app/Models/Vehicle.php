<?php

namespace App\Models;

use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'plate',
        'type',
        'capacity',
        'driver_id',
        'status',
        'notes',
        'service_zone_id',
    ];

    protected $casts = [
        'capacity' => 'integer',
    ];

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function serviceZone()
    {
        return $this->belongsTo(ServiceZone::class);
    }

    public function trips()
    {
        return $this->hasMany(TransportTrip::class);
    }

    public function hasPlannedTrips(): bool
    {
        return $this->trips()
            ->whereDate('service_date', '>=', now()->toDateString())
            ->exists();
    }
}
