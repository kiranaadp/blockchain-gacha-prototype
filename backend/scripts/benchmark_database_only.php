<?php

declare(strict_types=1);

/**
 * Database-only reference benchmark.
 *
 * Measures a single MySQL/InnoDB transaction containing:
 *  - the production WalletLedgerService::reserveForPull operation,
 *  - a PHP CSPRNG-based 70/25/5 prize selection, and
 *  - an audit/result insert into a temporary table.
 *
 * This is an application/database baseline, not a full HTTP/API measurement.
 * It does not claim public cryptographic verifiability.
 *
 * Usage (from backend/):
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=... php scripts/benchmark_database_only.php
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\WalletLedgerService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function benchmarkPercentile(array $values, float $p): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values, SORT_NUMERIC);
    $index = max(0, min(count($values) - 1, (int) ceil(($p / 100) * count($values)) - 1));

    return round((float) $values[$index], 3);
}

function benchmarkMedian(array $values): ?float
{
    if ($values === []) {
        return null;
    }

    sort($values, SORT_NUMERIC);
    $count = count($values);
    $middle = intdiv($count, 2);
    $median = ($count % 2 === 0)
        ? (((float) $values[$middle - 1] + (float) $values[$middle]) / 2)
        : (float) $values[$middle];

    return round($median, 3);
}

function benchmarkSummary(array $values): array
{
    if ($values === []) {
        return ['count' => 0, 'mean_ms' => null, 'median_ms' => null, 'p95_ms' => null, 'min_ms' => null, 'max_ms' => null, 'stddev_ms' => null];
    }
    $mean = array_sum($values) / count($values);
    // Sample standard deviation (n - 1), consistent with the Student-t confidence intervals.
    $variance = array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $values))
        / max(1, count($values) - 1);

    return [
        'count' => count($values),
        'mean_ms' => round($mean, 3),
        'median_ms' => benchmarkMedian($values),
        'p95_ms' => benchmarkPercentile($values, 95),
        'min_ms' => round(min($values), 3),
        'max_ms' => round(max($values), 3),
        'stddev_ms' => round(sqrt($variance), 3),
    ];
}

$driver = DB::connection()->getDriverName();
if ($driver !== 'mysql') {
    fwrite(STDERR, "This benchmark requires MySQL/InnoDB; current driver is {$driver}.\n");
    exit(2);
}

$warmups = (int) (getenv('BENCHMARK_WARMUP') ?: 20);
$samples = (int) (getenv('BENCHMARK_SAMPLES') ?: 100);
$priceIdr = (int) (getenv('BENCHMARK_PRICE_IDR') ?: 10000);
if ($warmups < 0 || $warmups > 1000 || $samples < 10 || $samples > 1000 || $priceIdr <= 0) {
    throw new RuntimeException('Invalid benchmark parameters.');
}

$runId = now()->format('YmdHis').'-'.bin2hex(random_bytes(4));
$email = "architecture-benchmark-{$runId}@example.test";
$wallet = null;
$user = null;
$tempTable = 'architecture_benchmark_draws';
$latencies = [];
$ledger = $app->make(WalletLedgerService::class);
$totalDraws = $warmups + $samples;
$initialBalance = $totalDraws * $priceIdr;

try {
    $user = User::query()->create([
        'public_id' => (string) Str::uuid(),
        'name' => 'Architecture Benchmark',
        'email' => $email,
        'password' => 'benchmark-only-not-a-login',
        'status' => 'ACTIVE',
    ]);
    $wallet = Wallet::query()->create([
        'user_id' => $user->id,
        'currency' => 'IDR',
        'available_balance' => $initialBalance,
        'reserved_balance' => 0,
        'version' => 0,
    ]);

    DB::statement("CREATE TEMPORARY TABLE {$tempTable} (
        draw_id CHAR(66) NOT NULL PRIMARY KEY,
        prize_id VARCHAR(32) NOT NULL,
        random_bucket SMALLINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    for ($index = 0; $index < $totalDraws; $index++) {
        $drawId = '0x'.bin2hex(random_bytes(32));
        $started = hrtime(true);

        DB::transaction(function () use ($ledger, $wallet, $drawId, $priceIdr, $index, $tempTable): void {
            $bucket = random_int(0, 99);
            $prizeId = $bucket < 70 ? 'PRIZE_COMMON' : ($bucket < 95 ? 'PRIZE_RARE' : 'PRIZE_SSR');

            $ledger->reserveForPull(
                walletId: (int) $wallet->id,
                amountIdr: $priceIdr,
                pullId: $drawId,
                idempotencyKey: "architecture_benchmark:{$drawId}",
            );

            DB::table($tempTable)->insert([
                'draw_id' => $drawId,
                'prize_id' => $prizeId,
                'random_bucket' => $bucket,
            ]);
        });

        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        if ($index >= $warmups) {
            $latencies[] = round($elapsedMs, 3);
        }
    }

    $wallet->refresh();
    $ledgerCount = WalletLedger::query()
        ->where('wallet_id', $wallet->id)
        ->where('entry_type', WalletLedger::TYPE_PULL_RESERVE)
        ->count();
    $auditCount = (int) DB::table($tempTable)->count();
    $engineRow = DB::selectOne(
        'SELECT ENGINE AS engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
        ['wallets'],
    );
    $versionRow = DB::selectOne('SELECT VERSION() AS version, @@transaction_isolation AS isolation_level');
    $passed = $wallet->available_balance === 0
        && $wallet->reserved_balance === $initialBalance
        && $ledgerCount === $totalDraws
        && $auditCount === $totalDraws
        && count($latencies) === $samples;

    $result = [
        'experiment' => 'database_only_wallet_and_audit_reference_benchmark',
        'generated_at' => now()->toIso8601String(),
        'runtime' => [
            'php_version' => PHP_VERSION,
            'database_driver' => $driver,
            'database_version' => $versionRow->version ?? null,
            'table_engine' => $engineRow->engine ?? null,
            'transaction_isolation' => $versionRow->isolation_level ?? null,
        ],
        'parameters' => [
            'warmup_trials' => $warmups,
            'measured_trials' => $samples,
            'pull_price_idr' => $priceIdr,
            'prize_weights_pct' => ['PRIZE_COMMON' => 70, 'PRIZE_RARE' => 25, 'PRIZE_SSR' => 5],
        ],
        'timing_boundary' => 'One MySQL transaction: WalletLedgerService reservation + PHP random_int prize selection + temporary audit-row insert; excludes HTTP, payment provider, blockchain, and physical device.',
        'latency_ms' => benchmarkSummary($latencies),
        'integrity' => [
            'wallet_initial_available_idr' => $initialBalance,
            'wallet_final_available_idr' => $wallet->available_balance,
            'wallet_final_reserved_idr' => $wallet->reserved_balance,
            'reserve_ledger_rows' => $ledgerCount,
            'audit_rows' => $auditCount,
            'passed' => $passed,
        ],
        'samples_ms' => $latencies,
        'limitations' => [
            'This is a controlled database-only reference, not the complete production player workflow.',
            'The prize draw uses server-side PHP CSPRNG and the audit row is private to the database operator; it is not independently verifiable by a player.',
            'The timing boundary is not directly equivalent to commit-reveal or blockchain request-to-fulfillment latency.',
            'No testnet, VRF subscription, fiat payment, or production pricing is included.',
        ],
    ];

    $output = getenv('DB_BENCHMARK_OUTPUT') ?: base_path('storage/app/architecture-db-only-results.json');
    $directory = dirname($output);
    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException("Unable to create benchmark output directory: {$directory}");
    }
    file_put_contents($output, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    echo json_encode([
        'output' => $output,
        'latency_ms' => $result['latency_ms'],
        'integrity' => $result['integrity'],
        'runtime' => $result['runtime'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

    if (! $passed) {
        throw new RuntimeException('Database-only benchmark integrity assertions failed.');
    }
} finally {
    try {
        DB::statement("DROP TEMPORARY TABLE IF EXISTS {$tempTable}");
    } catch (Throwable) {
        // Preserve the original benchmark failure.
    }

    if ($wallet !== null) {
        WalletLedger::query()->where('wallet_id', $wallet->id)->delete();
        $wallet->delete();
    }
    if ($user !== null) {
        $user->delete();
    }
}
