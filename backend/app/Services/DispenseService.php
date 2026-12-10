<?php

namespace App\Services;

use App\Contracts\MqttPublisher;
use App\Exceptions\DeviceStateUnknownException;
use App\Models\DispenseJob;
use App\Models\Machine;
use App\Models\OutboxMessage;
use App\Models\Pull;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DispenseService
{
    public function __construct(
        private readonly MqttPublisher $mqtt,
        private readonly WalletLedgerService $walletLedger,
    ) {}

    public function dispatchCommand(DispenseJob $job): DispenseJob
    {
        /** @var array{job: DispenseJob, machine_code: string, should_publish: bool} $prepared */
        $prepared = DB::transaction(function () use ($job): array {
            /** @var DispenseJob $locked */
            $locked = DispenseJob::query()
                ->whereKey($job->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'UNKNOWN') {
                throw new DeviceStateUnknownException();
            }

            $hasUnknownOnMachine = DispenseJob::query()
                ->where('machine_id', $locked->machine_id)
                ->where('status', 'UNKNOWN')
                ->exists();

            if ($hasUnknownOnMachine) {
                throw new DeviceStateUnknownException(
                    'Machine has an unreconciled UNKNOWN dispense job; actuator dispatch is blocked.'
                );
            }

            /** @var Machine $machine */
            $machine = Machine::query()->whereKey($locked->machine_id)->firstOrFail();

            if (in_array($locked->status, ['DISPENSED', 'FAILED'], true)) {
                return [
                    'job' => $locked,
                    'machine_code' => $machine->machine_code,
                    'should_publish' => false,
                ];
            }

            $locked->forceFill([
                'status' => 'COMMAND_SENT',
                'attempt_count' => $locked->attempt_count + 1,
                'last_command_at' => now(),
            ])->save();

            Pull::query()
                ->where('pull_id', $locked->pull_id)
                ->whereIn('status', ['DRAW_COMPLETED', 'DISPENSE_PENDING'])
                ->update(['status' => 'DISPENSE_PENDING']);

            return [
                'job' => $locked,
                'machine_code' => $machine->machine_code,
                'should_publish' => true,
            ];
        });

        if ($prepared['should_publish']) {
            $this->mqtt->publish(
                topic: $this->topic($prepared['machine_code'], 'cmd/dispense'),
                payload: [
                    'dispense_id' => $prepared['job']->dispense_id,
                    'pull_id' => $prepared['job']->pull_id,
                    'prize_id' => $prepared['job']->prize_id,
                    'machine_code' => $prepared['machine_code'],
                    'issued_at' => now()->toIso8601String(),
                ],
                qos: (int) config('services.mqtt.qos', 1),
            );
        }

        return $prepared['job'];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleTelemetry(string $machineCode, string $dispenseId, array $payload): DispenseJob
    {
        $status = strtoupper((string) ($payload['status'] ?? ''));
        if (! in_array($status, ['ACTUATING', 'DISPENSED', 'UNKNOWN', 'FAILED'], true)) {
            throw new InvalidArgumentException("Unsupported dispense telemetry status: {$status}");
        }

        return DB::transaction(function () use ($machineCode, $dispenseId, $status, $payload): DispenseJob {
            /** @var Machine $machine */
            $machine = Machine::query()
                ->where('machine_code', $machineCode)
                ->firstOrFail();

            $machine->forceFill(['last_seen_at' => now()])->save();

            /** @var DispenseJob $job */
            $job = DispenseJob::query()
                ->where('dispense_id', $dispenseId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($job->machine_id !== $machine->id) {
                throw new InvalidArgumentException('Dispense job does not belong to this machine.');
            }

            /** @var Pull $pull */
            $pull = Pull::query()
                ->where('pull_id', $job->pull_id)
                ->lockForUpdate()
                ->firstOrFail();

            $job->last_device_message = $payload;

            // Terminal states are idempotent under MQTT QoS 1 duplicate delivery.
            if (in_array($job->status, ['DISPENSED', 'FAILED'], true)) {
                $job->save();

                return $job;
            }

            if ($status === 'ACTUATING') {
                if (in_array($job->status, ['PREPARED', 'COMMAND_SENT', 'ACTUATING'], true)) {
                    $job->status = 'ACTUATING';
                    $job->save();

                    if (! in_array($pull->status, ['UNKNOWN', 'COMPLETED', 'REFUND_PENDING', 'REFUNDED'], true)) {
                        $pull->forceFill(['status' => 'ACTUATING'])->save();
                    }
                }

                return $job;
            }

            if ($status === 'UNKNOWN') {
                $job->forceFill([
                    'status' => 'UNKNOWN',
                    'sensor_result' => substr((string) ($payload['sensor_result'] ?? 'POWER_OR_NET_LOSS'), 0, 24),
                ])->save();

                $pull->forceFill(['status' => 'UNKNOWN'])->save();

                return $job;
            }

            if ($status === 'DISPENSED') {
                return $this->settleDispensed(
                    $job,
                    $pull,
                    substr((string) ($payload['sensor_result'] ?? 'ITEM_DETECTED'), 0, 24),
                );
            }

            return $this->refundFailed(
                $job,
                $pull,
                substr((string) ($payload['sensor_result'] ?? 'NO_DROP_DETECTED'), 0, 24),
                substr((string) ($payload['reason_code'] ?? 'DISPENSE_FAILED'), 0, 40),
            );
        });
    }

    public function reconcileUnknown(
        DispenseJob $job,
        string $resolution,
        string $reasonCode = 'OPERATOR_RECONCILIATION',
    ): DispenseJob {
        $normalized = strtoupper($resolution);
        if (! in_array($normalized, ['DISPENSED', 'FAILED'], true)) {
            throw new InvalidArgumentException("Invalid reconciliation resolution: {$resolution}");
        }

        /** @var array{job: DispenseJob, machine_code: string} $result */
        $result = DB::transaction(function () use ($job, $normalized, $reasonCode): array {
            /** @var DispenseJob $locked */
            $locked = DispenseJob::query()
                ->whereKey($job->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'UNKNOWN') {
                throw new InvalidArgumentException("Dispense job {$locked->dispense_id} is not in UNKNOWN state.");
            }

            /** @var Pull $pull */
            $pull = Pull::query()
                ->where('pull_id', $locked->pull_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Machine $machine */
            $machine = Machine::query()->whereKey($locked->machine_id)->firstOrFail();

            $updated = $normalized === 'DISPENSED'
                ? $this->settleDispensed($locked, $pull, 'RECONCILED_DISPENSED')
                : $this->refundFailed($locked, $pull, 'RECONCILED_FAILED', $reasonCode);

            return [
                'job' => $updated,
                'machine_code' => $machine->machine_code,
            ];
        });

        $this->mqtt->publish(
            topic: $this->topic($result['machine_code'], 'cmd/reconcile'),
            payload: [
                'dispense_id' => $result['job']->dispense_id,
                'resolution' => $normalized,
                'reconciled_at' => now()->toIso8601String(),
            ],
            qos: (int) config('services.mqtt.qos', 1),
        );

        return $result['job'];
    }

    private function settleDispensed(DispenseJob $job, Pull $pull, string $sensorResult): DispenseJob
    {
        $this->walletLedger->settlePull(
            walletId: $pull->wallet_id,
            amountIdr: $pull->price_idr,
            pullId: $pull->pull_id,
            idempotencyKey: "pull_settle:{$pull->pull_id}",
        );

        $job->forceFill([
            'status' => 'DISPENSED',
            'device_confirmed_at' => now(),
            'sensor_result' => $sensorResult,
        ])->save();

        $pull->forceFill([
            'status' => 'COMPLETED',
            'completed_at' => now(),
        ])->save();

        return $job;
    }

    private function refundFailed(
        DispenseJob $job,
        Pull $pull,
        string $sensorResult,
        string $reasonCode,
    ): DispenseJob {
        $ledgerEntry = $this->walletLedger->refundPull(
            walletId: $pull->wallet_id,
            amountIdr: $pull->price_idr,
            pullId: $pull->pull_id,
            idempotencyKey: "pull_refund:{$pull->pull_id}",
        );

        $reasonHash = '0x'.hash('sha256', $reasonCode);
        $ledgerEntryHash = '0x'.hash('sha256', implode('|', [
            (string) $ledgerEntry->id,
            $pull->pull_id,
            (string) $ledgerEntry->amount,
            $ledgerEntry->idempotency_key,
        ]));

        Refund::query()->firstOrCreate(
            ['pull_id' => $pull->pull_id],
            [
                'wallet_ledger_id' => $ledgerEntry->id,
                'amount' => $pull->price_idr,
                'reason_code' => substr($reasonCode, 0, 40),
                'reason_hash' => $reasonHash,
                'ledger_entry_hash' => $ledgerEntryHash,
                'status' => 'PENDING_AUDIT',
            ],
        );

        OutboxMessage::query()->firstOrCreate(
            ['deduplication_key' => "record_refund:{$pull->pull_id}"],
            [
                'aggregate_type' => 'REFUND',
                'aggregate_id' => $pull->pull_id,
                'event_type' => 'RECORD_REFUND_ONCHAIN',
                'payload' => [
                    'pull_id' => $pull->pull_id,
                    'amount_idr' => $pull->price_idr,
                    'ledger_entry_hash' => $ledgerEntryHash,
                    'reason_hash' => $reasonHash,
                ],
                'status' => 'PENDING',
                'available_at' => now(),
            ],
        );

        $job->forceFill([
            'status' => 'FAILED',
            'device_confirmed_at' => now(),
            'sensor_result' => $sensorResult,
        ])->save();

        $pull->forceFill([
            'status' => 'REFUND_PENDING',
            'completed_at' => now(),
        ])->save();

        return $job;
    }

    private function topic(string $machineCode, string $suffix): string
    {
        $prefix = trim((string) config('services.mqtt.topic_prefix', 'gacha'), '/');

        return "{$prefix}/{$machineCode}/{$suffix}";
    }
}
