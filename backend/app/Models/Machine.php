<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Machine extends Model
{
    protected $fillable = [
        'machine_code',
        'name',
        'status',
        'device_key_hash',
        'last_seen_at',
    ];

    protected $hidden = [
        'device_key_hash',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(MachineSession::class);
    }
}
