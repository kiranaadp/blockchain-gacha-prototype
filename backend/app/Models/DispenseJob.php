<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispenseJob extends Model
{
    protected $fillable = [
        'pull_id',
        'dispense_id',
        'machine_id',
        'prize_id',
        'status',
        'attempt_count',
        'last_command_at',
        'device_confirmed_at',
        'sensor_result',
        'last_device_message',
    ];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'last_command_at' => 'datetime',
            'device_confirmed_at' => 'datetime',
            'last_device_message' => 'array',
        ];
    }

    public function pull(): BelongsTo
    {
        return $this->belongsTo(Pull::class, 'pull_id', 'pull_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
