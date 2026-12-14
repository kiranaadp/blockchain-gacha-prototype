<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use App\Exceptions\InsufficientBalanceException;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\WalletLedgerService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WalletLedgerConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This suite must run against MySQL, not SQLite.');
        }

        $table = DB::selectOne(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['wallets'],
        );

        $this->assertNotNull($table, 'The wallets table must exist.');
        $this->assertSame('INNODB', strtoupper((string) $table->ENGINE));
    }

    public function test_wallet_reservations_preserve_balance_invariants_under_mysql_concurrency(): void
    {
        $service = app(WalletLedgerService::class);

        // Scenario 1: a normal reservation succeeds exactly once.
        $normalWallet = $this->createWallet(10_000);
        $normalEntry = $service->reserveForPull(
            $normalWallet->id,
            10_000,
            $this->pullId(1),
            'mysql:normal:1',
        );

        $normalWallet->refresh();
        $this->assertSame(WalletLedger::TYPE_PULL_RESERVE, $normalEntry->entry_type);
        $this->assertSame(0, $normalWallet->available_balance);
        $this->assertSame(10_000, $normalWallet->reserved_balance);
        $this->assertSame(1, WalletLedger::query()->where('wallet_id', $normalWallet->id)->count());

        // Scenario 2: 100 insufficient-balance attempts must not create ledger entries.
        $insufficientWallet = $this->createWallet(5_000);
        $rejected = 0;

        for ($i = 1; $i <= 100; $i++) {
            try {
                $service->reserveForPull(
                    $insufficientWallet->id,
                    10_000,
                    $this->pullId(1_000 + $i),
                    'mysql:insufficient:'.$i,
                );
            } catch (InsufficientBalanceException) {
                $rejected++;
            }
        }

        $insufficientWallet->refresh();
        $this->assertSame(100, $rejected);
        $this->assertSame(5_000, $insufficientWallet->available_balance);
        $this->assertSame(0, $insufficientWallet->reserved_balance);
        $this->assertSame(0, WalletLedger::query()->where('wallet_id', $insufficientWallet->id)->count());

        // Scenarios 3-5: repeat each concurrent workload in 30 independent groups.
        // Every group gets a fresh wallet so the result is independently observable.
        for ($group = 1; $group <= 30; $group++) {
            // Ten independent requests compete for one available pull.
            $onePullWallet = $this->createWallet(10_000);
            $onePullResults = $this->runConcurrentReservations(
                $onePullWallet,
                10_000,
                10,
                "mysql:one-pull:group:{$group}",
                pullSeed: 20_000 + ($group * 100),
            );

            $this->assertSame(1, $this->countStatus($onePullResults, 'reserved'), "One-pull group {$group}");
            $this->assertSame(9, $this->countStatus($onePullResults, 'insufficient_balance'), "One-pull group {$group}");
            $onePullWallet->refresh();
            $this->assertSame(0, $onePullWallet->available_balance, "One-pull available balance, group {$group}");
            $this->assertSame(10_000, $onePullWallet->reserved_balance, "One-pull reserved balance, group {$group}");
            $this->assertSame(1, WalletLedger::query()->where('wallet_id', $onePullWallet->id)->count());

            // Ten independent requests compete for five available pulls.
            $fivePullWallet = $this->createWallet(50_000);
            $fivePullResults = $this->runConcurrentReservations(
                $fivePullWallet,
                10_000,
                10,
                "mysql:five-pulls:group:{$group}",
                pullSeed: 30_000 + ($group * 100),
            );

            $this->assertSame(5, $this->countStatus($fivePullResults, 'reserved'), "Five-pull group {$group}");
            $this->assertSame(5, $this->countStatus($fivePullResults, 'insufficient_balance'), "Five-pull group {$group}");
            $fivePullWallet->refresh();
            $this->assertSame(0, $fivePullWallet->available_balance, "Five-pull available balance, group {$group}");
            $this->assertSame(50_000, $fivePullWallet->reserved_balance, "Five-pull reserved balance, group {$group}");
            $this->assertSame(5, WalletLedger::query()->where('wallet_id', $fivePullWallet->id)->count());

            // Ten retries with the same Pull ID and idempotency key must resolve to one ledger entry.
            $duplicateWallet = $this->createWallet(10_000);
            $duplicatePullId = $this->pullId(50_000 + $group);
            $duplicateKey = "mysql:duplicate-request:group:{$group}";

            $duplicateResults = $this->runConcurrentReservations(
                $duplicateWallet,
                10_000,
                10,
                "mysql:duplicate:group:{$group}",
                $duplicatePullId,
                $duplicateKey,
                60_000 + ($group * 100),
            );

            $this->assertSame(10, $this->countStatus($duplicateResults, 'reserved'), "Duplicate request group {$group}");
            $ledgerIds = array_values(array_unique(array_map(
                static fn (array $result): int => (int) $result['ledger_id'],
                $duplicateResults,
            )));
            $this->assertCount(1, $ledgerIds, "Duplicate ledger entries, group {$group}");

            $duplicateWallet->refresh();
            $this->assertSame(0, $duplicateWallet->available_balance, "Duplicate available balance, group {$group}");
            $this->assertSame(10_000, $duplicateWallet->reserved_balance, "Duplicate reserved balance, group {$group}");
            $this->assertSame(1, WalletLedger::query()->where('wallet_id', $duplicateWallet->id)->count());
        }
    }

    private function createWallet(int $availableBalance): Wallet
    {
        $user = User::query()->create([
            'public_id' => (string) Str::uuid(),
            'name' => 'MySQL Concurrency Test',
            'email' => 'mysql-concurrency-'.Str::uuid().'@example.test',
            'password' => bcrypt(Str::random(32)),
        ]);

        return Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => $availableBalance,
            'reserved_balance' => 0,
            'version' => 0,
        ]);
    }

    /**
     * @return array<int, array{status: string, ledger_id?: int, message?: string}>
     */
    private function runConcurrentReservations(
        Wallet $wallet,
        int $amount,
        int $workerCount,
        string $keyPrefix,
        ?string $sharedPullId = null,
        ?string $sharedIdempotencyKey = null,
        int $pullSeed = 20_000,
    ): array {
        $directory = storage_path('framework/testing/mysql-concurrency/'.Str::uuid());
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create temporary concurrency directory.');
        }

        $barrierPath = $directory.'/GO';
        $workerPath = base_path('tests/Support/mysql-wallet-concurrency-worker.php');
        $processes = [];

        $connection = config('database.connections.mysql');
        $childEnvironment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'DB_SOCKET' => (string) ($connection['unix_socket'] ?? ''),
            'DB_URL' => '',
        ];

        try {
            for ($i = 0; $i < $workerCount; $i++) {
                $pullId = $sharedPullId ?? $this->pullId($pullSeed + $i);
                $idempotencyKey = $sharedIdempotencyKey ?? $keyPrefix.':'.$i;
                $readyPath = $directory.'/ready-'.$i;

                $process = new Process([
                    PHP_BINARY,
                    $workerPath,
                    (string) $wallet->id,
                    (string) $amount,
                    $pullId,
                    $idempotencyKey,
                    $barrierPath,
                    $readyPath,
                ], base_path(), $childEnvironment);

                $process->setTimeout(60);
                $process->start();
                $processes[] = $process;
            }

            // Wait until every child has booted Laravel and opened its own MySQL connection.
            $readyDeadline = microtime(true) + 45;
            while (count(glob($directory.'/ready-*') ?: []) < $workerCount) {
                foreach ($processes as $process) {
                    if ($process->isTerminated() && ! $process->isSuccessful()) {
                        throw new RuntimeException(
                            'A concurrency worker exited before the barrier: '.$process->getErrorOutput()
                        );
                    }
                }

                if (microtime(true) >= $readyDeadline) {
                    throw new RuntimeException('Timed out waiting for all MySQL workers to become ready.');
                }

                usleep(20_000);
            }

            file_put_contents($barrierPath, 'go');

            $results = [];
            foreach ($processes as $process) {
                $process->wait();

                if (! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'MySQL concurrency worker failed: '.$process->getErrorOutput().' '.$process->getOutput()
                    );
                }

                $results[] = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }

            foreach (glob($directory.'/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    /**
     * @param array<int, array{status: string}> $results
     */
    private function countStatus(array $results, string $status): int
    {
        return count(array_filter(
            $results,
            static fn (array $result): bool => $result['status'] === $status,
        ));
    }

    private function pullId(int $seed): string
    {
        return '0x'.str_pad(dechex($seed), 64, '0', STR_PAD_LEFT);
    }
}
