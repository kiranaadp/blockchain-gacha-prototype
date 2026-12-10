<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChainTransaction extends Model
{
    protected $fillable = [
        'chain_id',
        'purpose',
        'pull_id',
        'contract_address',
        'tx_hash',
        'tx_nonce',
        'tx_status',
        'gas_used',
        'effective_gas_price',
        'block_number',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'chain_id' => 'integer',
            'tx_nonce' => 'integer',
            'gas_used' => 'integer',
            'block_number' => 'integer',
        ];
    }

    public function pull(): BelongsTo
    {
        return $this->belongsTo(Pull::class, 'pull_id', 'pull_id');
    }
}
