<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutboxMessage extends Model
{
    protected $fillable = [
        'deduplication_key',
        'aggregate_type',
        'aggregate_id',
        'event_type',
        'payload',
        'status',
        'attempt_count',
        'available_at',
        'processed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempt_count' => 'integer',
            'available_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Reclaim PROCESSING rows whose worker lease expired after a crash or termination.
     *
     * @param  list<string>  $eventTypes
     */
    public static function reclaimStaleProcessing(array $eventTypes, ?int $leaseSeconds = null): int
    {
        $lease = $leaseSeconds ?? max(1, (int) config('services.outbox.processing_lease_seconds', 120));
        $now = now();
        $staleCutoff = $now->copy()->subSeconds($lease);

        return self::query()
            ->where('status', 'PROCESSING')
            ->whereIn('event_type', $eventTypes)
            ->where('updated_at', '<=', $staleCutoff)
            ->update([
                'status' => 'PENDING',
                'available_at' => $now,
                'last_error' => 'Recovered stale PROCESSING lease after worker interruption.',
                'updated_at' => $now,
            ]);
    }
}
