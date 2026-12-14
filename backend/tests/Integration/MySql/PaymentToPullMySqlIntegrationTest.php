<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use App\Contracts\BlockchainRelayer;
use App\Models\PaymentOrder;
use App\Models\Pull;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentToPullMySqlIntegrationTest extends TestCase
{
    use DatabaseMigrations;

    private const SERVER_KEY = 'SB-Mid-server-PAYMENT-TO-PULL-TEST';
    private const DEVICE_SECRET = 'dev-device-secret-gacha-001';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This integration scenario must run against MySQL/InnoDB.');
        }

        $this->seed(PrototypeSeeder::class);
        Config::set('services.midtrans.is_production', false);
        Config::set('services.midtrans.server_key', self::SERVER_KEY);
        Config::set('services.midtrans.signature_secret_key', self::SERVER_KEY);
        Config::set('services.midtrans.webhook_server_key', '');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', false);
        Config::set('services.midtrans.core_api_base_url', 'https://api.sandbox.midtrans.com');
        Config::set('services.blockchain.chain_id', 84532);
        Config::set('services.blockchain.contract_address', '0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8');

        $this->app->instance(BlockchainRelayer::class, new class implements BlockchainRelayer {
            public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array
            {
                return [
                    'machine_id_bytes32' => '0x690afac1685603e9dd9c797a5ad1a2ee57bfed375240a8494aede21e849bbf18',
                    'typed_data_hash' => '0x'.str_repeat('12', 32),
                    'player_signature_valid' => $playerSignature !== null,
                    'backend_signature' => $signAsBackend ? '0x'.str_repeat('cd', 64).'1c' : null,
                ];
            }

            public function submitDraw(array $auth, string $playerSignature, string $backendSignature): array { return []; }
            public function recordRefund(string $pullId, int $amountIdr, string $ledgerEntryHash, string $reasonHash): array { return []; }
            public function syncDraw(string $pullId, ?int $fromBlock = null): array { return []; }
            public function cancelPendingDraw(string $pullId, string $reasonHash): array { return []; }
            public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array
            {
                return ['valid' => true, 'recovered_address' => $expectedAddress];
            }
        });
    }

    public function test_same_bca_va_settlement_credit_funds_a_pull_reservation_in_mysql(): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_ends_with($request->url(), '/v2/charge')) {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'mid-tx-integrated-001',
                    'transaction_status' => 'pending',
                    'expiry_time' => '2026-12-20 12:00:00',
                    'va_numbers' => [['bank' => 'bca', 'va_number' => '8800123456789012']],
                ], 201);
            }

            if (preg_match('#/v2/([^/]+)/status$#', $request->url(), $matches) === 1) {
                return Http::response([
                    'status_code' => '200',
                    'order_id' => $matches[1],
                    'transaction_id' => 'mid-tx-integrated-001',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                    'gross_amount' => '10000.00',
                    'currency' => 'IDR',
                ], 200);
            }

            return Http::response([], 404);
        });

        $registration = $this->postJson('/api/v1/auth/register', [
            'name' => 'Integrated MySQL Player',
            'email' => 'integrated-mysql-player@example.test',
            'password' => 'secret1234',
        ])->assertCreated();
        $token = (string) $registration->json('data.token');
        $user = User::query()->where('email', 'integrated-mysql-player@example.test')->firstOrFail();

        // Step 1: create the BCA VA Sandbox order.
        $topup = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'integrated-payment-pull-001')
            ->postJson('/api/v1/topups', [
                'amount' => 10000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ])->assertCreated()
            ->assertJsonPath('data.status', 'PENDING');
        $orderId = (string) $topup->json('data.order_id');

        // Step 2: process a signed settlement webhook; Status API response is mocked.
        $grossAmount = '10000.00';
        $statusCode = '200';
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'transaction_id' => 'mid-tx-integrated-001',
            'currency' => 'IDR',
            'payment_type' => 'bank_transfer',
            'signature_key' => hash('sha512', $orderId.$statusCode.$grossAmount.self::SERVER_KEY),
        ])->assertOk()
          ->assertJsonPath('data.status', 'SETTLED');

        $paymentOrder = PaymentOrder::query()->where('order_id', $orderId)->firstOrFail();
        $wallet = Wallet::query()->where('user_id', $user->id)->where('currency', 'IDR')->firstOrFail();
        $this->assertSame($wallet->id, $paymentOrder->wallet_id);
        $this->assertSame(10000, $wallet->fresh()->available_balance);

        // Step 3: issue a machine session and prepare a pull against the same wallet.
        $session = $this->withHeader('X-Device-Auth', self::DEVICE_SECRET)
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertCreated();
        $nonce = (string) $session->json('nonce');

        $prepare = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'integrated-pull-001')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
                'player_address' => '0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE',
            ])->assertCreated();
        $pullId = (string) $prepare->json('data.pull_id');

        // Step 4: confirm the pull. The relayer is mocked, but real MySQL ledger/outbox
        // operations are exercised; this does not submit a live blockchain VRF request.
        $signature = '0x'.str_repeat('ab', 64).'1b';
        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $signature,
            ])->assertStatus(202)
              ->assertJsonPath('data.status', 'RESERVED');

        $pull = Pull::query()->where('pull_id', $pullId)->firstOrFail();
        $wallet->refresh();

        $this->assertSame($paymentOrder->wallet_id, $pull->wallet_id);
        $this->assertSame(0, $wallet->available_balance);
        $this->assertSame(10000, $wallet->reserved_balance);
        $this->assertSame(1, WalletLedger::query()->where('wallet_id', $wallet->id)
            ->where('entry_type', WalletLedger::TYPE_TOPUP_CREDIT)->count());
        $this->assertSame(1, WalletLedger::query()->where('wallet_id', $wallet->id)
            ->where('entry_type', WalletLedger::TYPE_PULL_RESERVE)->count());
        $this->assertDatabaseHas('outbox_messages', [
            'aggregate_id' => $pullId,
            'event_type' => 'SUBMIT_DRAW_ONCHAIN',
            'status' => 'PENDING',
        ]);
    }
}
