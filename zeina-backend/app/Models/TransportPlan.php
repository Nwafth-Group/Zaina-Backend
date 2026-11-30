<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransportPlan extends Model
{
    protected $fillable = [
        'service_date',
        'generated_at',
        'stats',
        'issues',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'stats' => 'array',
        'issues' => 'array',
    ];
}
