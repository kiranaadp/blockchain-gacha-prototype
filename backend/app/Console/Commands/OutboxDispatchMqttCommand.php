<?php

namespace App\Console\Commands;

use App\Models\DispenseJob;
use App\Models\OutboxMessage;
use App\Services\DispenseService;
use Illuminate\Console\Command;
use Throwable;

class OutboxDispatchMqttCommand extends Command
{
    protected $signature = 'outbox:dispatch-mqtt {--limit=25 : Maximum pending outbox messages to process}';

    protected $description = 'Dispatch pending DISPATCH_DISPENSE outbox messages to ESP32 over MQTT (QoS 1)';

    public function handle(DispenseService $dispenseService): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $messages = OutboxMessage::query()
            ->where('status', 'PENDING')
            ->where('event_type', 'DISPATCH_DISPENSE')
            ->where('available_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $dispatched = 0;
        foreach ($messages as $msg) {
            try {
                $dispenseId = (string) ($msg->payload['dispense_id'] ?? $msg->aggregate_id);
                $job = DispenseJob::query()->where('dispense_id', $dispenseId)->firstOrFail();

                $dispenseService->dispatchCommand($job);

                $msg->forceFill([
                    'status' => 'PROCESSED',
                    'processed_at' => now(),
                    'attempt_count' => $msg->attempt_count + 1,
                ])->save();
                $dispatched++;
            } catch (Throwable $e) {
                $msg->forceFill([
                    'attempt_count' => $msg->attempt_count + 1,
                    'last_error' => $e->getMessage(),
                    'available_at' => now()->addSeconds(15),
                ])->save();
                $this->error("Outbox #{$msg->id} failed: {$e->getMessage()}");
            }
        }

        $this->info("Dispatched {$dispatched} dispense command(s).");

        return self::SUCCESS;
    }
}
