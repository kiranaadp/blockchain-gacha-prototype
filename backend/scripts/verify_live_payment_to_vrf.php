<?php

declare(strict_types=1);

/**
 * Read-only evidence reconciler for a genuinely live Midtrans-to-VRF run.
 *
 * Usage from backend/:
 *   php scripts/verify_live_payment_to_vrf.php <midtrans_order_id> <pull_id>
 *
 * This script never changes records, triggers payment, or submits blockchain transactions.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\DrawRecord;
use App\Models\PaymentOrder;
use App\Models\PaymentWebhookEvent;
use App\Models\Pull;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$orderId = trim((string) ($argv[1] ?? ''));
$pullId = trim((string) ($argv[2] ?? ''));

if ($orderId === '' || $pullId === '') {
    fwrite(STDERR, "Usage: php scripts/verify_live_payment_to_vrf.php <midtrans_order_id> <pull_id>\n");
    exit(2);
}

$order = PaymentOrder::query()->where('order_id', $orderId)->first();
$pull = Pull::query()->where('pull_id', $pullId)->first();

if ($order === null || $pull === null) {
    fwrite(STDERR, json_encode([
        'verified' => false,
        'checks' => [
            'payment_order_found' => $order !== null,
            'pull_found' => $pull !== null,
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit(1);
}

$wallet = Wallet::query()->find($order->wallet_id);
$webhook = PaymentWebhookEvent::query()
    ->where('order_id', $orderId)
    ->orderByDesc('id')
    ->first();

$topupEntries = WalletLedger::query()
    ->where('wallet_id', $order->wallet_id)
    ->where('entry_type', WalletLedger::TYPE_TOPUP_CREDIT)
    ->where('reference_type', 'PAYMENT_ORDER')
    ->where('reference_id', $orderId)
    ->get();

$reserveEntries = WalletLedger::query()
    ->where('wallet_id', $pull->wallet_id)
    ->where('entry_type', WalletLedger::TYPE_PULL_RESERVE)
    ->where('reference_type', 'PULL')
    ->where('reference_id', $pullId)
    ->get();

$draw = DrawRecord::query()->where('pull_id', $pullId)->first();
$outbox = DB::table('outbox_messages')
    ->where('aggregate_id', $pullId)
    ->where('event_type', 'SUBMIT_DRAW_ONCHAIN')
    ->orderByDesc('id')
    ->first();

$walletLedgerTotals = DB::table('wallet_ledger')
    ->where('wallet_id', $order->wallet_id)
    ->selectRaw('COALESCE(SUM(available_delta), 0) AS available_delta_sum')
    ->selectRaw('COALESCE(SUM(reserved_delta), 0) AS reserved_delta_sum')
    ->first();

$walletLedgerReconciled = $wallet !== null
    && (int) $walletLedgerTotals->available_delta_sum === (int) $wallet->available_balance
    && (int) $walletLedgerTotals->reserved_delta_sum === (int) $wallet->reserved_balance;

$checks = [
    'payment_order_settled' => $order->local_status === 'SETTLED',
    'settlement_webhook_signature_valid' => $webhook !== null && $webhook->signature_valid === true,
    'settlement_status_api_verified' => $webhook !== null && $webhook->status_api_verified === true,
    'settlement_webhook_processed' => $webhook !== null && $webhook->processing_status === 'PROCESSED',
    'payment_and_pull_same_user' => (int) $order->user_id === (int) $pull->user_id,
    'payment_and_pull_same_wallet' => (int) $order->wallet_id === (int) $pull->wallet_id,
    'wallet_exists' => $wallet !== null,
    'exactly_one_matching_topup_credit' => $topupEntries->count() === 1
        && (int) $topupEntries->first()->amount === (int) $order->amount,
    'exactly_one_matching_pull_reservation' => $reserveEntries->count() === 1
        && (int) $reserveEntries->first()->amount === (int) $pull->price_idr,
    'chain_outbox_record_exists' => $outbox !== null,
    'draw_record_fulfilled' => $draw !== null && $draw->draw_status === 'FULFILLED',
    'base_sepolia_chain' => $draw !== null && (int) $draw->chain_id === 84532,
    'request_and_fulfillment_transaction_hashes_present' => $draw !== null
        && is_string($draw->request_tx_hash) && $draw->request_tx_hash !== ''
        && is_string($draw->fulfillment_tx_hash) && $draw->fulfillment_tx_hash !== '',
    'vrf_request_id_present' => $draw !== null && is_string($draw->vrf_request_id) && $draw->vrf_request_id !== '',
    'wallet_balances_match_ledger_delta_totals' => $walletLedgerReconciled,
];

$verified = ! in_array(false, $checks, true);

$result = [
    'experiment' => 'live_midtrans_settlement_to_base_sepolia_vrf_evidence_reconciliation',
    'verified' => $verified,
    'order_id' => $orderId,
    'pull_id' => $pullId,
    'wallet_id' => $wallet?->id,
    'amount_idr' => (int) $order->amount,
    'pull_price_idr' => (int) $pull->price_idr,
    'payment_status' => $order->local_status,
    'wallet' => $wallet === null ? null : [
        'available_balance_idr' => (int) $wallet->available_balance,
        'reserved_balance_idr' => (int) $wallet->reserved_balance,
    ],
    'draw' => $draw === null ? null : [
        'chain_id' => (int) $draw->chain_id,
        'contract_address' => $draw->contract_address,
        'vrf_request_id' => $draw->vrf_request_id,
        'request_tx_hash' => $draw->request_tx_hash,
        'fulfillment_tx_hash' => $draw->fulfillment_tx_hash,
        'draw_status' => $draw->draw_status,
        'config_version' => (int) $draw->config_version,
        'config_hash' => $draw->config_hash,
        'prize_id' => $draw->prize_id,
        'random_word_hex' => $draw->random_word_hex,
    ],
    'outbox' => $outbox === null ? null : [
        'status' => $outbox->status,
        'attempt_count' => (int) $outbox->attempt_count,
    ],
    'checks' => $checks,
    'limitations' => [
        'Read-only database evidence reconciliation; it does not independently query Base Sepolia RPC.',
        'Cross-check request/fulfillment transaction hashes and draw state against the public explorer or on-chain audit endpoint before publication.',
        'Run only after a real Sandbox settlement and a real fulfillment transaction have completed for the same player wallet.',
    ],
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
exit($verified ? 0 : 1);
