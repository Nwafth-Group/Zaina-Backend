<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportLegOverride extends Model
{
    public const MODE_VEHICLE = 'vehicle';

    public const MODE_EXTERNAL = 'external';

    protected $fillable = [
        'service_date',
        'leg_key',
        'mode',
        'vehicle_id',
        'allow_minutes',
        'note',
        'created_by',
    ];

    protected $casts = [
        'allow_minutes' => 'integer',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }
}
