<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletLedger extends Model
{
    public const TYPE_TOPUP_CREDIT = 'TOPUP_CREDIT';
    public const TYPE_PULL_RESERVE = 'PULL_RESERVE';
    public const TYPE_PULL_SETTLE = 'PULL_SETTLE';
    public const TYPE_PULL_REFUND = 'PULL_REFUND';
    public const TYPE_PULL_RELEASE = 'PULL_RELEASE';

    protected $table = 'wallet_ledger';

    public $timestamps = false;

    protected $fillable = [
        'wallet_id',
        'entry_type',
        'reference_type',
        'reference_id',
        'amount',
        'available_delta',
        'reserved_delta',
        'idempotency_key',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'available_delta' => 'integer',
            'reserved_delta' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }
}
