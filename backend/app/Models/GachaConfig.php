<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GachaConfig extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'config_version',
        'config_hash',
        'manifest_hash',
        'manifest_uri',
        'manifest_canonical',
        'manifest_json',
        'total_weight',
        'local_status',
        'proposal_tx_hash',
        'activation_tx_hash',
        'proposed_at',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'config_version' => 'integer',
            'manifest_json' => 'array',
            'total_weight' => 'integer',
            'proposed_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }
}
