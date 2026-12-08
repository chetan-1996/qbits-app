<?php

namespace App\Models\Pmsg;

use Illuminate\Database\Eloquent\Model;

class OemDevice extends Model
{
    protected $fillable = [
        'serial',
        'normalized_serial',
        'client_id',
        'gateway_serial',
        'normalized_gateway_serial',
        'imei',
        'connectivity_type',
        'model',
        'firmware_version',
        'rated_capacity_kw',
        'plant_name',
        'address',
        'latitude',
        'longitude',
        'first_communication_at',
        'last_communication_at',
        'server_flag',
    ];

    protected $casts = [
        'rated_capacity_kw'      => 'decimal:3',
        'latitude'               => 'decimal:6',
        'longitude'              => 'decimal:6',
        'first_communication_at' => 'datetime',
        'last_communication_at'  => 'datetime',
        'server_flag'            => 'integer',
    ];

    /**
     * Serial normalisation — Spec Section 6.2:
     * strip non-alphanumeric chars, then upper case.
     */
    public static function normalizeSerial(?string $serial): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $serial));
    }
}
