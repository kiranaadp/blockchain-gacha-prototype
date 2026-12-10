<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientBalanceException;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\WalletLedgerService;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiDatabaseIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_login_profile_signer_wallet_and_active_config(): void
    {
        $this->seed(PrototypeSeeder::class);

        $registerRes = $this->postJson('/api/v1/auth/register', [
            'name' => 'Player Satu',
            'email' => 'player1@example.com',
            'password' => 'secret1234',
        ]);

        $registerRes->assertStatus(201)
            ->assertJsonPath('data.user.email', 'player1@example.com')
            ->assertJsonPath('data.wallet.currency', 'IDR')
            ->assertJsonPath('data.wallet.available_balance', 0);

        $token = $registerRes->json('data.token');
        $this->assertNotEmpty($token);

        $signerKey = '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
        $signerAddr = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
        $challengeRes = $this->withToken($token)
            ->getJson("/api/v1/me/signers/challenge?chain_id=84532&signer_address={$signerAddr}")
            ->assertOk();
        $challengeMsg = (string) $challengeRes->json('data.message');
        $challengeSig = (string) app(\App\Services\ViemBlockchainRelayer::class)
            ->signPersonalMessage($signerKey, $challengeMsg)['signature'];

        $this->withToken($token)
            ->postJson('/api/v1/me/signers', [
                'chain_id' => 84532,
                'signer_address' => $signerAddr,
                'message' => $challengeMsg,
                'signature' => $challengeSig,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.signer_address', strtolower($signerAddr));

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonCount(1, 'data.signers');

        $this->withToken($token)
            ->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonPath('data.reserved_balance', 0);

        $this->getJson('/api/v1/configs/active')
            ->assertOk()
            ->assertJsonPath('data.config_version', 1)
            ->assertJsonPath('data.total_weight', 100);

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('active_config_version', 1);
    }

    public function test_wallet_ledger_enforces_idempotency_and_non_negative_invariants(): void
    {
        $user = User::query()->create([
            'public_id' => '11111111-1111-4111-8111-111111111111',
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'password' => 'password123',
            'status' => 'ACTIVE',
        ]);

        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => 0,
            'reserved_balance' => 0,
            'version' => 0,
        ]);

        $order = PaymentOrder::query()->create([
            'order_id' => 'GCH-20261210-000001',
            'idempotency_key' => 'topup-key-1',
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'provider' => 'MIDTRANS',
            'payment_method' => 'qris',
            'amount' => 50000,
            'currency' => 'IDR',
            'local_status' => 'PENDING',
        ]);

        /** @var WalletLedgerService $ledger */
        $ledger = app(WalletLedgerService::class);

        // Credit topup idempotently
        $entry1 = $ledger->creditTopup($order, 'topup:GCH-20261210-000001');
        $entry2 = $ledger->creditTopup($order, 'topup:GCH-20261210-000001');
        $this->assertSame($entry1->id, $entry2->id);

        $wallet->refresh();
        $this->assertSame(50000, $wallet->available_balance);
        $this->assertSame(0, $wallet->reserved_balance);

        // Reserve 10,000 IDR
        $ledger->reserveForPull($wallet->id, 10000, '0xpull1', 'pull_reserve:0xpull1');
        $wallet->refresh();
        $this->assertSame(40000, $wallet->available_balance);
        $this->assertSame(10000, $wallet->reserved_balance);

        // Attempting to reserve more than available fails and preserves balances
        try {
            $ledger->reserveForPull($wallet->id, 45000, '0xpull2', 'pull_reserve:0xpull2');
            $this->fail('Expected InsufficientBalanceException');
        } catch (InsufficientBalanceException) {
            // expected
        }

        $wallet->refresh();
        $this->assertSame(40000, $wallet->available_balance);
        $this->assertSame(10000, $wallet->reserved_balance);

        // Settle pull consumes reserved balance
        $ledger->settlePull($wallet->id, 10000, '0xpull1', 'pull_settle:0xpull1');
        $wallet->refresh();
        $this->assertSame(40000, $wallet->available_balance);
        $this->assertSame(0, $wallet->reserved_balance);

        // Reserve & refund returns amount to available balance
        $ledger->reserveForPull($wallet->id, 10000, '0xpull3', 'pull_reserve:0xpull3');
        $ledger->refundPull($wallet->id, 10000, '0xpull3', 'pull_refund:0xpull3');
        $wallet->refresh();
        $this->assertSame(40000, $wallet->available_balance);
        $this->assertSame(0, $wallet->reserved_balance);
        $this->assertSame(5, WalletLedger::query()->where('wallet_id', $wallet->id)->count());
    }
}
