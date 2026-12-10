<?php

namespace App\Console\Commands;

use App\Models\DispenseJob;
use App\Services\DispenseService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class DispenseReconcileCommand extends Command
{
    protected $signature = 'dispense:reconcile
        {dispense_id : The dispense_id (0x...) stuck in UNKNOWN}
        {resolution : Resolution outcome (DISPENSED or FAILED)}
        {--reason=OPERATOR_RECONCILED : Reason code stored on refund audit if FAILED}';

    protected $description = 'Manually reconcile an UNKNOWN dispense job, settle or refund the pull, and unlock the ESP32 machine via MQTT';

    public function handle(DispenseService $dispenseService): int
    {
        $dispenseId = trim((string) $this->argument('dispense_id'));
        $resolution = strtoupper(trim((string) $this->argument('resolution')));
        $reason = substr(trim((string) $this->option('reason')) ?: 'OPERATOR_RECONCILED', 0, 40);

        $job = DispenseJob::query()->where('dispense_id', $dispenseId)->first();
        if ($job === null) {
            $this->error("Dispense job not found: {$dispenseId}");

            return self::FAILURE;
        }

        try {
            $updated = $dispenseService->reconcileUnknown($job, $resolution, $reason);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Reconciled {$updated->dispense_id} -> status={$updated->status} (sensor_result={$updated->sensor_result}).");

        return self::SUCCESS;
    }
}
