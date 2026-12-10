<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SignerChallenge extends Model
{
    protected $fillable = [
        'user_id',
        'chain_id',
        'signer_address',
        'nonce',
        'message',
        'expires_at',
        'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'chain_id' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
