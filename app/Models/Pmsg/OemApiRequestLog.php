<?php

namespace App\Models\Pmsg;

use Illuminate\Database\Eloquent\Model;

class OemApiRequestLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'request_id',
        'ip',
        'method',
        'endpoint',
        'http_status',
        'code',
    ];
}
