<?php

namespace App\Models\Pmsg;

use Illuminate\Database\Eloquent\Model;

class OemDailyGeneration extends Model
{
    protected $table = 'oem_daily_generation';

    protected $fillable = [
        'normalized_serial',
        'date',
        'energy_kwh',
        'data_status',
        'lifetime_kwh',
    ];

    protected $casts = [
        'date'         => 'date',
        'energy_kwh'   => 'decimal:3',
        'lifetime_kwh' => 'decimal:3',
    ];
}
