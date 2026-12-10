<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Pull extends Model
{
    protected $fillable = [
        'pull_id',
        'client_request_id',
        'user_id',
        'wallet_id',
        'machine_id',
        'machine_session_id',
        'machine_nonce',
        'machine_nonce_hash',
        'config_version',
        'price_idr',
        'player_address',
        'status',
        'player_signature',
        'backend_signature',
        'typed_data_hash',
        'request_deadline',
        'reserved_at',
        'submitted_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'config_version' => 'integer',
            'price_idr' => 'integer',
            'request_deadline' => 'datetime',
            'reserved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function machineSession(): BelongsTo
    {
        return $this->belongsTo(MachineSession::class);
    }

    public function drawRecord(): HasOne
    {
        return $this->hasOne(DrawRecord::class, 'pull_id', 'pull_id');
    }

    public function dispenseJob(): HasOne
    {
        return $this->hasOne(DispenseJob::class, 'pull_id', 'pull_id');
    }

    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class, 'pull_id', 'pull_id');
    }
}
