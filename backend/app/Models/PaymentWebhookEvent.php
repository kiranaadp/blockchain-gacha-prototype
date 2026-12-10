<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentWebhookEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'provider',
        'event_fingerprint',
        'order_id',
        'provider_transaction_id',
        'transaction_status',
        'signature_valid',
        'status_api_verified',
        'processing_status',
        'sanitized_payload',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'status_api_verified' => 'boolean',
            'sanitized_payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
