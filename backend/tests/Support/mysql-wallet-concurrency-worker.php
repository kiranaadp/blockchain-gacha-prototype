<?php

declare(strict_types=1);

use App\Exceptions\InsufficientBalanceException;
use App\Services\WalletLedgerService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$backendRoot = dirname(__DIR__, 2);
require $backendRoot.'/vendor/autoload.php';

$app = require $backendRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 7) {
    fwrite(STDERR, "Expected: walletId amount pullId idempotencyKey barrierPath readyPath\n");
    exit(2);
}

[, $walletId, $amount, $pullId, $idempotencyKey, $barrierPath, $readyPath] = $argv;

try {
    // Open an independent database connection before synchronizing the workers.
    DB::connection()->getPdo();
    if (file_put_contents($readyPath, (string) getmypid()) === false) {
        throw new RuntimeException('Unable to create worker readiness marker.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($barrierPath)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the concurrency barrier.');
        }

        usleep(10_000);
    }

    $entry = app(WalletLedgerService::class)->reserveForPull(
        (int) $walletId,
        (int) $amount,
        $pullId,
        $idempotencyKey,
    );

    fwrite(STDOUT, json_encode([
        'status' => 'reserved',
        'ledger_id' => $entry->id,
    ], JSON_THROW_ON_ERROR));
} catch (InsufficientBalanceException $exception) {
    fwrite(STDOUT, json_encode([
        'status' => 'insufficient_balance',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
}
