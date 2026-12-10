<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    protected $fillable = [
        'pull_id',
        'wallet_ledger_id',
        'amount',
        'reason_code',
        'reason_hash',
        'ledger_entry_hash',
        'status',
        'onchain_tx_hash',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
        ];
    }

    public function pull(): BelongsTo
    {
        return $this->belongsTo(Pull::class, 'pull_id', 'pull_id');
    }

    public function walletLedger(): BelongsTo
    {
        return $this->belongsTo(WalletLedger::class);
    }
}
