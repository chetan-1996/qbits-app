<?php

namespace App\Models\Pmsg;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

class OemApiClient extends Model
{
    protected $fillable = [
        'name',
        'client_id',
        'secret_hash',
        'secret_hash_previous',
        'rotation_ends_at',
        'environment',
        'status',
    ];

    protected $casts = [
        'rotation_ends_at' => 'datetime',
    ];

    /**
     * Active secret matches; during a rotation overlap the previous
     * secret also remains valid until rotation_ends_at (Spec 3.5).
     */
    public function secretMatches(string $plain): bool
    {
        if (Hash::check($plain, $this->secret_hash)) {
            return true;
        }

        return $this->secret_hash_previous
            && $this->rotation_ends_at
            && now()->lessThanOrEqualTo($this->rotation_ends_at)
            && Hash::check($plain, $this->secret_hash_previous);
    }
}
