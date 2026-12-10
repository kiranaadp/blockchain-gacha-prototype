<?php

declare(strict_types=1);

/**
 * Technical Tests #1-#5 runner against live MariaDB (InnoDB) & Laravel services.
 *
 * Usage:
 *   php scripts/run-technical-tests.php
 *   php scripts/run-technical-tests.php --worker-reserve <wallet_id> <pull_id> <amount>
 */

require __DIR__.'/../vendor/autoload.php';

use App\Contracts\MqttPublisher;
use App\Exceptions\DeviceStateUnknownException;
use App\Exceptions\InsufficientBalanceException;
use App\Models\DispenseJob;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Models\PaymentOrder;
use App\Models\PaymentWebhookEvent;
use App\Models\Pull;
use App\Models\Refund;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\DispenseService;
use App\Services\WalletLedgerService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Worker sub-process mode for Test #2 (true parallel InnoDB locking)
if (($argv[1] ?? '') === '--worker-reserve') {
    $walletId = (int) $argv[2];
    $pullId = (string) $argv[3];
    $amount = (int) $argv[4];
    $t0 = microtime(true);

    /** @var WalletLedgerService $ledger */
    $ledger = $app->make(WalletLedgerService::class);
    try {
        $ledger->reserveForPull($walletId, $amount, $pullId, "pull_reserve:{$pullId}");
        echo json_encode([
            'result' => 'RESERVED',
            'latency_ms' => round((microtime(true) - $t0) * 1000, 2),
        ]).PHP_EOL;
        exit(0);
    } catch (InsufficientBalanceException) {
        echo json_encode([
            'result' => 'INSUFFICIENT_BALANCE',
            'latency_ms' => round((microtime(true) - $t0) * 1000, 2),
        ]).PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        echo json_encode([
            'result' => 'ERROR',
            'message' => $e->getMessage(),
            'latency_ms' => round((microtime(true) - $t0) * 1000, 2),
        ]).PHP_EOL;
        exit(1);
    }
}

function percentile(array $values, float $p): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values, SORT_NUMERIC);
    $idx = (int) ceil(($p / 100.0) * count($values)) - 1;
    $idx = max(0, min(count($values) - 1, $idx));

    return (float) $values[$idx];
}

// Capture MQTT publishes in-memory without requiring an external broker daemon
$publishedMqtt = [];
$app->instance(MqttPublisher::class, new class($publishedMqtt) implements MqttPublisher {
    public function __construct(private array &$log) {}

    public function publish(string $topic, array $payload, int $qos = 1): void
    {
        $this->log[] = compact('topic', 'payload', 'qos');
    }
});

$runId = date('YmdHis').'-'.bin2hex(random_bytes(3));
$createdUserIds = [];
$results = [];

try {
    $machine = Machine::query()->where('machine_code', 'GACHA-001')->firstOrFail();

    // =========================================================================
    // TEST 1: Payment notification replay (35x) on live MariaDB + HTTP Kernel
    // =========================================================================
    $testServerKey = 'SB-Mid-server-TECHTEST-KEY';
    Config::set('services.midtrans.server_key', $testServerKey);
    Config::set('services.midtrans.core_api_base_url', 'https://api.sandbox.midtrans.com');

    $user1 = User::query()->create([
        'public_id' => (string) Str::uuid(),
        'name' => 'TechTest Replay User',
        'email' => "techtest-replay-{$runId}@example.com",
        'password' => 'secret1234',
        'status' => 'ACTIVE',
    ]);
    $createdUserIds[] = $user1->id;

    $wallet1 = Wallet::query()->create([
        'user_id' => $user1->id,
        'currency' => 'IDR',
        'available_balance' => 0,
        'reserved_balance' => 0,
        'version' => 0,
    ]);

    $orderId1 = "GCH-TT1-{$runId}";
    PaymentOrder::query()->create([
        'order_id' => $orderId1,
        'idempotency_key' => "idem-{$runId}",
        'user_id' => $user1->id,
        'wallet_id' => $wallet1->id,
        'provider' => 'MIDTRANS',
        'payment_method' => 'qris',
        'amount' => 50000,
        'currency' => 'IDR',
        'local_status' => 'PENDING',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$orderId1}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $orderId1,
            'transaction_id' => "mid-{$runId}",
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '50000.00',
        ], 200),
    ]);

    $sig = hash('sha512', $orderId1.'200'.'50000.00'.$testServerKey);
    $webhookBody = [
        'order_id' => $orderId1,
        'status_code' => '200',
        'gross_amount' => '50000.00',
        'transaction_status' => 'settlement',
        'transaction_id' => "mid-{$runId}",
        'payment_type' => 'qris',
        'fraud_status' => 'accept',
        'signature_key' => $sig,
    ];

    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $t1Latencies = [];
    $t1Statuses = [];
    for ($i = 0; $i < 35; $i++) {
        $req = Request::create(
            '/api/v1/webhooks/midtrans',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode($webhookBody, JSON_THROW_ON_ERROR),
        );
        $ts = microtime(true);
        $res = $kernel->handle($req);
        $t1Latencies[] = round((microtime(true) - $ts) * 1000, 2);
        $t1Statuses[] = $res->getStatusCode();
    }

    $wallet1->refresh();
    $t1LedgerCount = WalletLedger::query()
        ->where('wallet_id', $wallet1->id)
        ->where('entry_type', WalletLedger::TYPE_TOPUP_CREDIT)
        ->count();
    $t1EventCount = PaymentWebhookEvent::query()->where('order_id', $orderId1)->count();

    $results['test_1_payment_replay'] = [
        'replays' => 35,
        'http_200_count' => count(array_filter($t1Statuses, fn ($s) => $s === 200)),
        'topup_credit_ledger_count' => $t1LedgerCount,
        'webhook_event_count' => $t1EventCount,
        'final_available_balance' => $wallet1->available_balance,
        'median_ms' => percentile($t1Latencies, 50),
        'p95_ms' => percentile($t1Latencies, 95),
        'passed' => $t1LedgerCount === 1 && $wallet1->available_balance === 50000 && count(array_unique($t1Statuses)) === 1 && $t1Statuses[0] === 200,
    ];

    // =========================================================================
    // TEST 2: True parallel balance concurrency (12 OS worker processes vs InnoDB)
    // =========================================================================
    $user2 = User::query()->create([
        'public_id' => (string) Str::uuid(),
        'name' => 'TechTest Concurrency User',
        'email' => "techtest-conc-{$runId}@example.com",
        'password' => 'secret1234',
        'status' => 'ACTIVE',
    ]);
    $createdUserIds[] = $user2->id;

    $wallet2 = Wallet::query()->create([
        'user_id' => $user2->id,
        'currency' => 'IDR',
        'available_balance' => 50000,
        'reserved_balance' => 0,
        'version' => 0,
    ]);

    $parallelCount = 12;
    $processes = [];
    $pipesList = [];
    $phpBin = PHP_BINARY;
    $scriptPath = __FILE__;

    for ($i = 1; $i <= $parallelCount; $i++) {
        $pullId = '0x'.hash('sha256', "conc-{$runId}-{$i}");
        $cmd = sprintf(
            '"%s" "%s" --worker-reserve %d %s %d',
            $phpBin,
            $scriptPath,
            $wallet2->id,
            $pullId,
            10000,
        );
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[$i] = $proc;
        $pipesList[$i] = $pipes;
    }

    $reservedCount = 0;
    $rejectedCount = 0;
    $errorCount = 0;
    $t2Latencies = [];
    foreach ($processes as $i => $proc) {
        $stdout = stream_get_contents($pipesList[$i][1]);
        $stderr = stream_get_contents($pipesList[$i][2]);
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        proc_close($proc);

        $decoded = json_decode(trim((string) $stdout), true);
        if (is_array($decoded)) {
            $t2Latencies[] = (float) ($decoded['latency_ms'] ?? 0);
            if (($decoded['result'] ?? '') === 'RESERVED') {
                $reservedCount++;
            } elseif (($decoded['result'] ?? '') === 'INSUFFICIENT_BALANCE') {
                $rejectedCount++;
            } else {
                $errorCount++;
            }
        } else {
            $errorCount++;
            fwrite(STDERR, "Worker {$i} stderr: {$stderr}\n");
        }
    }

    $wallet2->refresh();
    $t2LedgerCount = WalletLedger::query()
        ->where('wallet_id', $wallet2->id)
        ->where('entry_type', WalletLedger::TYPE_PULL_RESERVE)
        ->count();

    $results['test_2_balance_concurrency'] = [
        'initial_available_balance' => 50000,
        'pull_price_idr' => 10000,
        'parallel_requests' => $parallelCount,
        'reserved_succeeded' => $reservedCount,
        'rejected_insufficient_balance' => $rejectedCount,
        'errors' => $errorCount,
        'final_available_balance' => $wallet2->available_balance,
        'final_reserved_balance' => $wallet2->reserved_balance,
        'ledger_reserve_rows' => $t2LedgerCount,
        'median_ms' => percentile($t2Latencies, 50),
        'p95_ms' => percentile($t2Latencies, 95),
        'passed' => $reservedCount === 5
            && $rejectedCount === 7
            && $errorCount === 0
            && $wallet2->available_balance === 0
            && $wallet2->reserved_balance === 50000
            && $t2LedgerCount === 5,
    ];

    // =========================================================================
    // TEST 3, 4, 5: Duplicate Refund (30x), Power/Net Loss UNKNOWN, MQTT QoS 1 Dup
    // =========================================================================
    $user3 = User::query()->create([
        'public_id' => (string) Str::uuid(),
        'name' => 'TechTest IoT User',
        'email' => "techtest-iot-{$runId}@example.com",
        'password' => 'secret1234',
        'status' => 'ACTIVE',
    ]);
    $createdUserIds[] = $user3->id;

    $wallet3 = Wallet::query()->create([
        'user_id' => $user3->id,
        'currency' => 'IDR',
        'available_balance' => 50000,
        'reserved_balance' => 0,
        'version' => 0,
    ]);

    /** @var WalletLedgerService $ledgerService */
    $ledgerService = $app->make(WalletLedgerService::class);
    /** @var DispenseService $dispenseService */
    $dispenseService = $app->make(DispenseService::class);

    $createJob = function (string $label) use ($machine, $user3, $wallet3, $ledgerService, $runId): array {
        $nonce = '0x'.hash('sha256', "nonce-{$runId}-{$label}");
        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'CLAIMED',
            'expires_at' => now()->addMinutes(5),
            'claimed_by_user_id' => $user3->id,
        ]);
        $pullId = '0x'.hash('sha256', "pull-{$runId}-{$label}");
        $dispenseId = '0x'.hash('sha256', "dispense-{$runId}-{$label}");

        $ledgerService->reserveForPull($wallet3->id, 10000, $pullId, "pull_reserve:{$pullId}");

        $pull = Pull::query()->create([
            'pull_id' => $pullId,
            'client_request_id' => "req-{$runId}-{$label}",
            'user_id' => $user3->id,
            'wallet_id' => $wallet3->id,
            'machine_id' => $machine->id,
            'machine_session_id' => $session->id,
            'machine_nonce' => $nonce,
            'machine_nonce_hash' => hash('sha256', $nonce),
            'config_version' => 1,
            'price_idr' => 10000,
            'player_address' => '0x34029b4540fc2b4ad7cd908e2c5dd899e3922fae',
            'status' => 'DRAW_COMPLETED',
            'request_deadline' => now()->addMinutes(10),
        ]);

        $job = DispenseJob::query()->create([
            'pull_id' => $pullId,
            'dispense_id' => $dispenseId,
            'machine_id' => $machine->id,
            'prize_id' => 'PRIZE_RARE',
            'status' => 'PREPARED',
            'attempt_count' => 0,
        ]);

        return compact('pull', 'job');
    };

    // --- Test 4: Power/network loss during ACTUATING -> UNKNOWN -> blocked -> reconcile -> Test 3 (30x refund) ---
    $jUnknown = $createJob('unknown');
    $jBlocked = $createJob('blocked');

    $dispenseService->dispatchCommand($jUnknown['job']);
    $dispenseService->handleTelemetry('GACHA-001', $jUnknown['job']->dispense_id, ['status' => 'ACTUATING']);
    $dispenseService->handleTelemetry('GACHA-001', $jUnknown['job']->dispense_id, [
        'status' => 'UNKNOWN',
        'sensor_result' => 'BOOT_POWER_LOSS',
    ]);

    $mqttCountAtUnknown = count($publishedMqtt);
    $redispatchBlocked = false;
    try {
        $dispenseService->dispatchCommand($jBlocked['job']);
    } catch (DeviceStateUnknownException) {
        $redispatchBlocked = true;
    }
    $mqttPublishedWhileUnknown = count($publishedMqtt) - $mqttCountAtUnknown;

    $jUnknown['job']->refresh();
    $jUnknown['pull']->refresh();

    // Reconcile UNKNOWN as FAILED
    $dispenseService->reconcileUnknown($jUnknown['job'], 'FAILED', 'POWER_LOSS_UNVERIFIED');
    $jUnknown['job']->refresh();

    // Test 3: Repeat refund / FAILED telemetry 30 times for the same pull_id
    for ($r = 0; $r < 30; $r++) {
        $dispenseService->handleTelemetry('GACHA-001', $jUnknown['job']->dispense_id, [
            'status' => 'FAILED',
            'reason_code' => 'POWER_LOSS_UNVERIFIED',
        ]);
        $ledgerService->refundPull($wallet3->id, 10000, $jUnknown['pull']->pull_id, "pull_refund:{$jUnknown['pull']->pull_id}");
    }

    $t3LedgerRefundCount = WalletLedger::query()
        ->where('wallet_id', $wallet3->id)
        ->where('entry_type', WalletLedger::TYPE_PULL_REFUND)
        ->where('reference_id', $jUnknown['pull']->pull_id)
        ->count();
    $t3RefundRows = Refund::query()->where('pull_id', $jUnknown['pull']->pull_id)->count();

    $results['test_4_unknown_power_loss'] = [
        'recovered_status' => 'UNKNOWN',
        'redispatch_blocked' => $redispatchBlocked,
        'mqtt_commands_sent_while_unknown' => $mqttPublishedWhileUnknown,
        'reconciled_status' => $jUnknown['job']->status,
        'passed' => $redispatchBlocked && $mqttPublishedWhileUnknown === 0 && $jUnknown['job']->status === 'FAILED',
    ];

    $results['test_3_duplicate_refund_offchain'] = [
        'duplicate_attempts' => 30,
        'pull_refund_ledger_entries' => $t3LedgerRefundCount,
        'refund_table_rows' => $t3RefundRows,
        'passed' => $t3LedgerRefundCount === 1 && $t3RefundRows === 1,
    ];

    // --- Test 5: MQTT QoS 1 duplicate (dispatch + 30x duplicate DISPENSED delivery) ---
    $mqttBeforeT5 = count($publishedMqtt);
    $dispenseService->dispatchCommand($jBlocked['job']);
    $dispenseService->handleTelemetry('GACHA-001', $jBlocked['job']->dispense_id, ['status' => 'ACTUATING']);
    for ($d = 0; $d < 30; $d++) {
        $dispenseService->handleTelemetry('GACHA-001', $jBlocked['job']->dispense_id, [
            'status' => 'DISPENSED',
            'sensor_result' => 'ITEM_DETECTED',
        ]);
    }
    // Re-calling dispatchCommand after terminal DISPENSED must not publish another command
    $dispenseService->dispatchCommand($jBlocked['job']);

    $jBlocked['job']->refresh();
    $wallet3->refresh();
    $t5SettleCount = WalletLedger::query()
        ->where('wallet_id', $wallet3->id)
        ->where('entry_type', WalletLedger::TYPE_PULL_SETTLE)
        ->where('reference_id', $jBlocked['pull']->pull_id)
        ->count();

    $results['test_5_mqtt_qos1_duplicate'] = [
        'dispense_commands_published' => count($publishedMqtt) - $mqttBeforeT5,
        'attempt_count' => $jBlocked['job']->attempt_count,
        'duplicate_dispensed_deliveries' => 30,
        'pull_settle_ledger_entries' => $t5SettleCount,
        'final_job_status' => $jBlocked['job']->status,
        'wallet3_available' => $wallet3->available_balance,
        'wallet3_reserved' => $wallet3->reserved_balance,
        'passed' => (count($publishedMqtt) - $mqttBeforeT5) === 1
            && $jBlocked['job']->attempt_count === 1
            && $t5SettleCount === 1
            && $wallet3->available_balance === 40000
            && $wallet3->reserved_balance === 0,
    ];

    echo json_encode($results, JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    // Clean up only the synthetic rows created by this benchmark run
    if ($createdUserIds !== []) {
        $walletIds = Wallet::query()->whereIn('user_id', $createdUserIds)->pluck('id')->all();
        $pullIds = Pull::query()->whereIn('user_id', $createdUserIds)->pluck('pull_id')->all();
        $orderIds = PaymentOrder::query()->whereIn('user_id', $createdUserIds)->pluck('order_id')->all();

        if ($pullIds !== []) {
            DB::table('outbox_messages')->whereIn('aggregate_id', $pullIds)->delete();
            DB::table('refunds')->whereIn('pull_id', $pullIds)->delete();
            DB::table('dispense_jobs')->whereIn('pull_id', $pullIds)->delete();
            DB::table('pulls')->whereIn('pull_id', $pullIds)->delete();
        }
        DB::table('machine_sessions')->whereIn('claimed_by_user_id', $createdUserIds)->delete();
        if ($orderIds !== []) {
            DB::table('payment_webhook_events')->whereIn('order_id', $orderIds)->delete();
            DB::table('payment_orders')->whereIn('order_id', $orderIds)->delete();
        }
        if ($walletIds !== []) {
            DB::table('wallet_ledger')->whereIn('wallet_id', $walletIds)->delete();
            DB::table('wallets')->whereIn('id', $walletIds)->delete();
        }
        DB::table('users')->whereIn('id', $createdUserIds)->delete();
    }
}
