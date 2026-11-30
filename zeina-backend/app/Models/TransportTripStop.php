<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportTripStop extends Model
{
    protected $fillable = [
        'transport_trip_id',
        'sequence',
        'location_type',
        'departure_point_id',
        'customer_address_id',
        'label',
        'latitude',
        'longitude',
        'planned_arrival_time',
        'planned_departure_time',
        'load_after',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'load_after' => 'integer',
    ];

    public function trip()
    {
        return $this->belongsTo(TransportTrip::class, 'transport_trip_id');
    }

    public function pickups()
    {
        return $this->hasMany(TransportLeg::class, 'pickup_stop_id');
    }

    public function dropoffs()
    {
        return $this->hasMany(TransportLeg::class, 'dropoff_stop_id');
    }
}
