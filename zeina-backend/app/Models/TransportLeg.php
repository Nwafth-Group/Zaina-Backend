<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportLeg extends Model
{
    public const TYPE_OUTBOUND = 'outbound';

    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_RETURN = 'return';

    protected $fillable = [
        'service_date',
        'leg_key',
        'worker_id',
        'type',
        'from_booking_id',
        'to_booking_id',
        'origin_key',
        'destination_key',
        'service_start',
        'service_end',
        'pickup_earliest',
        'pickup_latest',
        'dropoff_earliest',
        'dropoff_latest',
        'status',
        'manual_mode',
        'unserved_reason',
        'vehicle_id',
        'transport_trip_id',
        'pickup_stop_id',
        'dropoff_stop_id',
        'planned_pickup_time',
        'planned_dropoff_time',
        'pickup_order',
        'dropoff_order',
    ];

    protected $casts = [
        'pickup_order' => 'integer',
        'dropoff_order' => 'integer',
    ];

    public function worker()
    {
        return $this->belongsTo(Worker::class);
    }

    public function fromBooking()
    {
        return $this->belongsTo(Booking::class, 'from_booking_id');
    }

    public function toBooking()
    {
        return $this->belongsTo(Booking::class, 'to_booking_id');
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function pickupStop()
    {
        return $this->belongsTo(TransportTripStop::class, 'pickup_stop_id');
    }

    public function dropoffStop()
    {
        return $this->belongsTo(TransportTripStop::class, 'dropoff_stop_id');
    }

    public function trip()
    {
        return $this->belongsTo(TransportTrip::class, 'transport_trip_id');
    }
}
