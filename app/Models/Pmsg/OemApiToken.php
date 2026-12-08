<?php

namespace App\Models\Pmsg;

use Illuminate\Database\Eloquent\Model;

class OemApiToken extends Model
{
    protected $fillable = [
        'jti',
        'oem_api_client_id',
        'issued_at',
        'expires_at',
        'revoked',
    ];

    protected $casts = [
        'issued_at'  => 'datetime',
        'expires_at' => 'datetime',
        'revoked'    => 'boolean',
    ];
}
