<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Models\PaymentOrder;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class WalletLedgerService
{
    public function creditTopup(PaymentOrder $order, string $idempotencyKey): WalletLedger
    {
        return DB::transaction(function () use ($order, $idempotencyKey): WalletLedger {
            /** @var PaymentOrder $lockedOrder */
            $lockedOrder = PaymentOrder::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $existing = WalletLedger::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            if ($lockedOrder->local_status === 'SETTLED') {
                throw new RuntimeException("Payment order {$lockedOrder->order_id} is already settled.");
            }

            $entry = $this->applyMutation(
                walletId: $lockedOrder->wallet_id,
                entryType: WalletLedger::TYPE_TOPUP_CREDIT,
                referenceType: 'PAYMENT_ORDER',
                referenceId: $lockedOrder->order_id,
                amount: $lockedOrder->amount,
                availableDelta: $lockedOrder->amount,
                reservedDelta: 0,
                idempotencyKey: $idempotencyKey,
            );

            $lockedOrder->forceFill([
                'local_status' => 'SETTLED',
                'paid_at' => $lockedOrder->paid_at ?? now(),
            ])->save();

            return $entry;
        });
    }

    public function reserveForPull(int $walletId, int $amountIdr, string $pullId, string $idempotencyKey): WalletLedger
    {
        return $this->mutateInTransaction(
            walletId: $walletId,
            entryType: WalletLedger::TYPE_PULL_RESERVE,
            referenceType: 'PULL',
            referenceId: $pullId,
            amount: $amountIdr,
            availableDelta: -$amountIdr,
            reservedDelta: $amountIdr,
            idempotencyKey: $idempotencyKey,
        );
    }

    public function settlePull(int $walletId, int $amountIdr, string $pullId, string $idempotencyKey): WalletLedger
    {
        return $this->mutateInTransaction(
            walletId: $walletId,
            entryType: WalletLedger::TYPE_PULL_SETTLE,
            referenceType: 'PULL',
            referenceId: $pullId,
            amount: $amountIdr,
            availableDelta: 0,
            reservedDelta: -$amountIdr,
            idempotencyKey: $idempotencyKey,
        );
    }

    public function refundPull(int $walletId, int $amountIdr, string $pullId, string $idempotencyKey): WalletLedger
    {
        return $this->mutateInTransaction(
            walletId: $walletId,
            entryType: WalletLedger::TYPE_PULL_REFUND,
            referenceType: 'PULL',
            referenceId: $pullId,
            amount: $amountIdr,
            availableDelta: $amountIdr,
            reservedDelta: -$amountIdr,
            idempotencyKey: $idempotencyKey,
        );
    }

    public function releasePull(int $walletId, int $amountIdr, string $pullId, string $idempotencyKey): WalletLedger
    {
        return $this->mutateInTransaction(
            walletId: $walletId,
            entryType: WalletLedger::TYPE_PULL_RELEASE,
            referenceType: 'PULL',
            referenceId: $pullId,
            amount: $amountIdr,
            availableDelta: $amountIdr,
            reservedDelta: -$amountIdr,
            idempotencyKey: $idempotencyKey,
        );
    }

    private function mutateInTransaction(
        int $walletId,
        string $entryType,
        string $referenceType,
        string $referenceId,
        int $amount,
        int $availableDelta,
        int $reservedDelta,
        string $idempotencyKey,
    ): WalletLedger {
        return DB::transaction(function () use (
            $walletId,
            $entryType,
            $referenceType,
            $referenceId,
            $amount,
            $availableDelta,
            $reservedDelta,
            $idempotencyKey,
        ): WalletLedger {
            return $this->applyMutation(
                walletId: $walletId,
                entryType: $entryType,
                referenceType: $referenceType,
                referenceId: $referenceId,
                amount: $amount,
                availableDelta: $availableDelta,
                reservedDelta: $reservedDelta,
                idempotencyKey: $idempotencyKey,
            );
        });
    }

    private function applyMutation(
        int $walletId,
        string $entryType,
        string $referenceType,
        string $referenceId,
        int $amount,
        int $availableDelta,
        int $reservedDelta,
        string $idempotencyKey,
    ): WalletLedger {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Ledger mutation amount must be a positive integer IDR.');
        }

        /** @var Wallet $wallet */
        $wallet = Wallet::query()
            ->whereKey($walletId)
            ->lockForUpdate()
            ->firstOrFail();

        $existing = WalletLedger::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $nextAvailable = $wallet->available_balance + $availableDelta;
        $nextReserved = $wallet->reserved_balance + $reservedDelta;

        if ($nextAvailable < 0) {
            throw new InsufficientBalanceException($wallet->available_balance, abs($availableDelta));
        }
        if ($nextReserved < 0) {
            throw new RuntimeException(
                "Reserved balance cannot become negative (current={$wallet->reserved_balance}, delta={$reservedDelta})."
            );
        }

        $wallet->forceFill([
            'available_balance' => $nextAvailable,
            'reserved_balance' => $nextReserved,
            'version' => $wallet->version + 1,
        ])->save();

        return WalletLedger::query()->create([
            'wallet_id' => $wallet->id,
            'entry_type' => $entryType,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'amount' => $amount,
            'available_delta' => $availableDelta,
            'reserved_delta' => $reservedDelta,
            'idempotency_key' => $idempotencyKey,
            'created_at' => now(),
        ]);
    }
}
