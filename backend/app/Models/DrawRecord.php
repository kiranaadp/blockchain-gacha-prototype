<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrawRecord extends Model
{
    protected $fillable = [
        'pull_id',
        'chain_id',
        'contract_address',
        'vrf_request_id',
        'config_version',
        'config_hash',
        'request_tx_hash',
        'fulfillment_tx_hash',
        'request_block_number',
        'fulfillment_block_number',
        'random_word_hex',
        'prize_id',
        'draw_status',
    ];

    protected function casts(): array
    {
        return [
            'chain_id' => 'integer',
            'config_version' => 'integer',
            'request_block_number' => 'integer',
            'fulfillment_block_number' => 'integer',
        ];
    }

    public function pull(): BelongsTo
    {
        return $this->belongsTo(Pull::class, 'pull_id', 'pull_id');
    }
}
