<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSigner extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'chain_id',
        'signer_address',
        'auth_method',
        'is_primary',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'chain_id' => 'integer',
            'is_primary' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
