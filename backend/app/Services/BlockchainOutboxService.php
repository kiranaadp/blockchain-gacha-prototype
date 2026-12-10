<?php

namespace App\Services;

use App\Contracts\BlockchainRelayer;
use App\Models\ChainTransaction;
use App\Models\DispenseJob;
use App\Models\DrawRecord;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\OutboxMessage;
use App\Models\Pull;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BlockchainOutboxService
{
    public function __construct(
        private readonly BlockchainRelayer $relayer,
        private readonly WalletLedgerService $walletLedger,
    ) {}

    /**
     * Process pending SUBMIT_DRAW_ONCHAIN and RECORD_REFUND_ONCHAIN outbox messages.
     *
     * @return array{processed: int, failed: int}
     */
    public function processPendingMessages(int $limit = 25): array
    {
        OutboxMessage::reclaimStaleProcessing(['SUBMIT_DRAW_ONCHAIN', 'RECORD_REFUND_ONCHAIN']);
        $now = now();
        $messages = OutboxMessage::query()
            ->where('status', 'PENDING')
            ->whereIn('event_type', ['SUBMIT_DRAW_ONCHAIN', 'RECORD_REFUND_ONCHAIN'])
            ->where('available_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $processed = 0;
        $failed = 0;

        foreach ($messages as $message) {
            // Atomic claim prevents concurrent relayer workers from submitting duplicate txs.
            $claimed = OutboxMessage::query()
                ->whereKey($message->getKey())
                ->where('status', 'PENDING')
                ->where('available_at', '<=', $now)
                ->update([
                    'status' => 'PROCESSING',
                    'attempt_count' => $message->attempt_count + 1,
                ]);

            if ($claimed !== 1) {
                continue;
            }

            try {
                if ($message->event_type === 'SUBMIT_DRAW_ONCHAIN') {
                    $this->handleSubmitDraw($message);
                } elseif ($message->event_type === 'RECORD_REFUND_ONCHAIN') {
                    $this->handleRecordRefund($message);
                }

                OutboxMessage::query()->whereKey($message->getKey())->update([
                    'status' => 'PROCESSED',
                    'processed_at' => now(),
                    'last_error' => null,
                ]);
                $processed++;
            } catch (Throwable $e) {
                $attempts = $message->attempt_count + 1;
                $backoffSeconds = min(300, 15 * $attempts);

                OutboxMessage::query()->whereKey($message->getKey())->update([
                    'status' => 'PENDING',
                    'last_error' => $e->getMessage(),
                    'available_at' => now()->addSeconds($backoffSeconds),
                ]);
                $failed++;
            }
        }

        return compact('processed', 'failed');
    }

    /**
     * Poll pending on-chain draws and transition FULFILLED -> DRAW_COMPLETED + DISPATCH_DISPENSE,
     * or CANCELLED -> off-chain refund + RECORD_REFUND_ONCHAIN.
     *
     * @return array{fulfilled: int, cancelled: int, pending: int}
     */
    public function syncPendingDraws(int $limit = 25): array
    {
        $records = DrawRecord::query()
            ->where('draw_status', 'PENDING')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $fulfilled = 0;
        $cancelled = 0;
        $pending = 0;

        foreach ($records as $record) {
            $sync = $this->relayer->syncDraw(
                $record->pull_id,
                $record->request_block_number,
            );
            $onchainStatus = strtoupper((string) ($sync['draw_status'] ?? 'PENDING'));
            $cancelReasonCode = 'VRF_CANCELLED_ONCHAIN';

            // Auto-cancel timed-out VRF requests once on-chain minCancelDelay + configured timeout elapses.
            if ($onchainStatus === 'PENDING') {
                $requestedAt = (int) ($sync['requested_at'] ?? 0);
                $minCancelDelay = (int) ($sync['min_cancel_delay'] ?? 0);
                $blockTimestamp = (int) ($sync['block_timestamp'] ?? 0);
                $configuredTimeout = max(0, (int) config('services.blockchain.vrf_timeout_seconds', 300));
                $effectiveTimeout = max($minCancelDelay, $configuredTimeout);

                if ($requestedAt > 0 && $blockTimestamp >= ($requestedAt + $effectiveTimeout)) {
                    $cancelReasonCode = 'VRF_TIMEOUT';
                    $reasonHash = '0x'.hash('sha256', $cancelReasonCode);
                    $cancelRes = $this->relayer->cancelPendingDraw($record->pull_id, $reasonHash);
                    if ((int) ($cancelRes['draw_status'] ?? 0) === 3) {
                        if (! empty($cancelRes['tx_hash'])) {
                            ChainTransaction::query()->firstOrCreate(
                                [
                                    'chain_id' => (int) config('services.blockchain.chain_id', 84532),
                                    'tx_hash' => (string) $cancelRes['tx_hash'],
                                ],
                                [
                                    'purpose' => 'CANCEL_DRAW',
                                    'pull_id' => $record->pull_id,
                                    'contract_address' => strtolower((string) config('services.blockchain.contract_address', '')),
                                    'tx_status' => 'CONFIRMED',
                                    'gas_used' => $cancelRes['gas_used'] ?? null,
                                    'effective_gas_price' => isset($cancelRes['effective_gas_price']) ? (string) $cancelRes['effective_gas_price'] : null,
                                    'block_number' => $cancelRes['block_number'] ?? null,
                                ],
                            );
                        }
                        $onchainStatus = 'CANCELLED';
                    }
                }
            }

            if ($onchainStatus === 'FULFILLED') {
                DB::transaction(function () use ($record, $sync): void {
                    /** @var DrawRecord $lockedRecord */
                    $lockedRecord = DrawRecord::query()
                        ->whereKey($record->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedRecord->draw_status !== 'PENDING') {
                        return;
                    }

                    /** @var Pull $pull */
                    $pull = Pull::query()
                        ->where('pull_id', $lockedRecord->pull_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $prizeId = (string) ($sync['prize_id'] ?? '');
                    $lockedRecord->forceFill([
                        'draw_status' => 'FULFILLED',
                        'random_word_hex' => $sync['random_word_hex'] ?? null,
                        'prize_id' => $prizeId,
                        'fulfillment_tx_hash' => $sync['fulfillment_tx_hash'] ?? null,
                        'fulfillment_block_number' => $sync['fulfillment_block_number'] ?? null,
                    ])->save();

                    if (! in_array($pull->status, ['COMPLETED', 'REFUND_PENDING', 'REFUNDED'], true)) {
                        $pull->forceFill(['status' => 'DRAW_COMPLETED'])->save();
                    }

                    $dispenseId = '0x'.hash('sha256', "dispense:{$pull->pull_id}");
                    $job = DispenseJob::query()->firstOrCreate(
                        ['pull_id' => $pull->pull_id],
                        [
                            'dispense_id' => $dispenseId,
                            'machine_id' => $pull->machine_id,
                            'prize_id' => $prizeId !== '' ? $prizeId : 'UNKNOWN_PRIZE',
                            'status' => 'PREPARED',
                            'attempt_count' => 0,
                        ],
                    );

                    OutboxMessage::query()->firstOrCreate(
                        ['deduplication_key' => "dispatch_dispense:{$job->dispense_id}"],
                        [
                            'aggregate_type' => 'DISPENSE',
                            'aggregate_id' => $job->dispense_id,
                            'event_type' => 'DISPATCH_DISPENSE',
                            'payload' => [
                                'dispense_id' => $job->dispense_id,
                                'pull_id' => $pull->pull_id,
                                'prize_id' => $job->prize_id,
                            ],
                            'status' => 'PENDING',
                            'available_at' => now(),
                        ],
                    );
                });
                $fulfilled++;
            } elseif ($onchainStatus === 'CANCELLED') {
                DB::transaction(function () use ($record, $cancelReasonCode): void {
                    /** @var DrawRecord $lockedRecord */
                    $lockedRecord = DrawRecord::query()
                        ->whereKey($record->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedRecord->draw_status !== 'PENDING') {
                        return;
                    }

                    /** @var Pull $pull */
                    $pull = Pull::query()
                        ->where('pull_id', $lockedRecord->pull_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $lockedRecord->forceFill(['draw_status' => 'CANCELLED'])->save();

                    $ledgerEntry = $this->walletLedger->refundPull(
                        walletId: $pull->wallet_id,
                        amountIdr: $pull->price_idr,
                        pullId: $pull->pull_id,
                        idempotencyKey: "pull_refund:{$pull->pull_id}",
                    );

                    $reasonCode = $cancelReasonCode;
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
                            'reason_code' => $reasonCode,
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

                    $pull->forceFill([
                        'status' => 'REFUND_PENDING',
                        'completed_at' => now(),
                    ])->save();
                });
                $cancelled++;
            } else {
                $pending++;
            }
        }

        return compact('fulfilled', 'cancelled', 'pending');
    }

    private function handleSubmitDraw(OutboxMessage $message): void
    {
        $pullId = (string) ($message->payload['pull_id'] ?? $message->aggregate_id);

        /** @var Pull $pull */
        $pull = Pull::query()->where('pull_id', $pullId)->firstOrFail();

        if (! $pull->player_signature || ! $pull->backend_signature) {
            throw new RuntimeException("Pull {$pullId} is missing EIP-712 signatures.");
        }

        /** @var Machine $machine */
        $machine = Machine::query()->whereKey($pull->machine_id)->firstOrFail();
        $config = GachaConfig::query()->where('config_version', $pull->config_version)->first();

        $chainId = (int) config('services.blockchain.chain_id', 84532);
        $contractAddress = strtolower((string) config('services.blockchain.contract_address', ''));

        $auth = [
            'pullId' => $pull->pull_id,
            'player' => $pull->player_address,
            'machineId' => $machine->machine_code,
            'machineNonce' => $pull->machine_nonce,
            'configVersion' => $pull->config_version,
            'priceIdr' => $pull->price_idr,
            'deadline' => $pull->request_deadline->getTimestamp(),
        ];

        $res = $this->relayer->submitDraw($auth, $pull->player_signature, $pull->backend_signature);

        DB::transaction(function () use ($pull, $config, $chainId, $contractAddress, $res): void {
            /** @var Pull $lockedPull */
            $lockedPull = Pull::query()->whereKey($pull->getKey())->lockForUpdate()->firstOrFail();

            if (! empty($res['tx_hash'])) {
                ChainTransaction::query()->firstOrCreate(
                    ['chain_id' => $chainId, 'tx_hash' => $res['tx_hash']],
                    [
                        'purpose' => 'REQUEST_DRAW',
                        'pull_id' => $lockedPull->pull_id,
                        'contract_address' => $contractAddress,
                        'tx_nonce' => $res['tx_nonce'] ?? null,
                        'tx_status' => 'CONFIRMED',
                        'gas_used' => $res['gas_used'] ?? null,
                        'effective_gas_price' => isset($res['effective_gas_price']) ? (string) $res['effective_gas_price'] : null,
                        'block_number' => $res['block_number'] ?? null,
                    ],
                );
            }

            $drawStatusCode = (int) ($res['draw_status'] ?? 1);
            $drawStatus = match ($drawStatusCode) {
                2 => 'FULFILLED',
                3 => 'CANCELLED',
                default => 'PENDING',
            };

            DrawRecord::query()->updateOrCreate(
                ['pull_id' => $lockedPull->pull_id],
                [
                    'chain_id' => $chainId,
                    'contract_address' => $contractAddress,
                    'vrf_request_id' => $res['vrf_request_id'] ?? null,
                    'config_version' => $lockedPull->config_version,
                    'config_hash' => (string) ($res['config_hash'] ?? $config?->config_hash ?? '0x'.str_repeat('0', 64)),
                    'request_tx_hash' => $res['tx_hash'] ?? null,
                    'request_block_number' => $res['block_number'] ?? null,
                    'draw_status' => $drawStatus,
                ],
            );

            if ($lockedPull->status === 'RESERVED' || $lockedPull->status === 'SUBMITTED') {
                $lockedPull->forceFill([
                    'status' => $drawStatus === 'PENDING' ? 'VRF_PENDING' : $lockedPull->status,
                    'submitted_at' => $lockedPull->submitted_at ?? now(),
                ])->save();
            }
        });
    }

    private function handleRecordRefund(OutboxMessage $message): void
    {
        $pullId = (string) ($message->payload['pull_id'] ?? $message->aggregate_id);

        /** @var Refund $refund */
        $refund = Refund::query()->where('pull_id', $pullId)->firstOrFail();

        /** @var Pull $pull */
        $pull = Pull::query()->where('pull_id', $pullId)->firstOrFail();

        $chainId = (int) config('services.blockchain.chain_id', 84532);
        $contractAddress = strtolower((string) config('services.blockchain.contract_address', ''));

        $res = $this->relayer->recordRefund(
            pullId: $refund->pull_id,
            amountIdr: $refund->amount,
            ledgerEntryHash: $refund->ledger_entry_hash,
            reasonHash: $refund->reason_hash,
        );

        DB::transaction(function () use ($refund, $pull, $chainId, $contractAddress, $res): void {
            /** @var Refund $lockedRefund */
            $lockedRefund = Refund::query()->whereKey($refund->getKey())->lockForUpdate()->firstOrFail();

            /** @var Pull $lockedPull */
            $lockedPull = Pull::query()->whereKey($pull->getKey())->lockForUpdate()->firstOrFail();

            if (! empty($res['tx_hash'])) {
                ChainTransaction::query()->firstOrCreate(
                    ['chain_id' => $chainId, 'tx_hash' => $res['tx_hash']],
                    [
                        'purpose' => 'RECORD_REFUND',
                        'pull_id' => $lockedRefund->pull_id,
                        'contract_address' => $contractAddress,
                        'tx_status' => 'CONFIRMED',
                        'gas_used' => $res['gas_used'] ?? null,
                        'effective_gas_price' => isset($res['effective_gas_price']) ? (string) $res['effective_gas_price'] : null,
                        'block_number' => $res['block_number'] ?? null,
                    ],
                );
            }

            $lockedRefund->forceFill([
                'status' => 'RECORDED_ONCHAIN',
                'onchain_tx_hash' => $res['tx_hash'] ?? $lockedRefund->onchain_tx_hash,
            ])->save();

            if ($lockedPull->status === 'REFUND_PENDING') {
                $lockedPull->forceFill(['status' => 'REFUNDED'])->save();
            }
        });
    }
}
