<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportTrip extends Model
{
    protected $fillable = [
        'service_date',
        'vehicle_id',
        'driver_id',
        'sequence',
        'planned_start_time',
        'planned_end_time',
        'max_load',
        'drive_minutes',
        'status',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'max_load' => 'integer',
        'drive_minutes' => 'integer',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function stops()
    {
        return $this->hasMany(TransportTripStop::class)->orderBy('sequence');
    }

    public function legs()
    {
        return $this->hasMany(TransportLeg::class);
    }
}
