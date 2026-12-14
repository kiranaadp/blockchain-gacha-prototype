<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use App\Models\PaymentOrder;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MidtransWebhookMySqlTest extends TestCase
{
    use DatabaseMigrations;

    private const SIGNATURE_SECRET = 'MYSQL-INTEGRATION-SIGNATURE-SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This suite must run against MySQL, not SQLite.');
        }

        Config::set('services.midtrans.is_production', false);
        Config::set('services.midtrans.server_key', 'SB-Mid-server-MYSQL-TEST');
        Config::set('services.midtrans.signature_secret_key', self::SIGNATURE_SECRET);
        Config::set('services.midtrans.webhook_server_key', '');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', false);
        Config::set('services.midtrans.core_api_base_url', 'https://api.sandbox.midtrans.com');
    }

    public function test_one_hundred_duplicate_settlement_webhooks_credit_mysql_wallet_exactly_once(): void
    {
        $user = User::query()->create([
            'public_id' => (string) Str::uuid(),
            'name' => 'MySQL Webhook Replay Test',
            'email' => 'mysql-webhook-'.Str::uuid().'@example.test',
            'password' => bcrypt(Str::random(32)),
        ]);

        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => 0,
            'reserved_balance' => 0,
            'version' => 0,
        ]);

        $orderId = 'GCH-MYSQL-REPLAY-'.Str::upper(Str::random(12));
        PaymentOrder::query()->create([
            'order_id' => $orderId,
            'idempotency_key' => 'mysql-webhook-replay-'.Str::uuid(),
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'provider' => 'MIDTRANS',
            'payment_method' => 'va',
            'bank_code' => 'bca',
            'amount' => 10_000,
            'currency' => 'IDR',
            'local_status' => 'PENDING',
            'provider_status' => 'pending',
            'provider_transaction_id' => 'mysql-midtrans-tx-001',
        ]);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$orderId.'/status' => Http::response([
                'status_code' => '200',
                'order_id' => $orderId,
                'transaction_id' => 'mysql-midtrans-tx-001',
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
        ]);

        $statusCode = '200';
        $grossAmount = '10000.00';
        $payload = [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'transaction_id' => 'mysql-midtrans-tx-001',
            'currency' => 'IDR',
            'payment_type' => 'bank_transfer',
            'signature_key' => hash(
                'sha512',
                $orderId.$statusCode.$grossAmount.self::SIGNATURE_SECRET,
            ),
        ];

        for ($attempt = 1; $attempt <= 100; $attempt++) {
            $response = $this->postJson('/api/v1/webhooks/midtrans', $payload);

            $response->assertOk()
                ->assertJsonPath('data.order_id', $orderId)
                ->assertJsonPath('data.status', 'SETTLED')
                ->assertJsonPath('data.provider_status', 'settlement')
                ->assertJsonPath('data.already_processed', $attempt > 1);
        }

        $wallet->refresh();
        $order = PaymentOrder::query()->where('order_id', $orderId)->firstOrFail();

        $this->assertSame('SETTLED', $order->local_status);
        $this->assertSame(10_000, $wallet->available_balance);
        $this->assertSame(0, $wallet->reserved_balance);
        $this->assertSame(1, WalletLedger::query()
            ->where('wallet_id', $wallet->id)
            ->where('entry_type', WalletLedger::TYPE_TOPUP_CREDIT)
            ->count());
        $this->assertSame(1, PaymentWebhookEvent::query()
            ->where('order_id', $orderId)
            ->count());

        Http::assertSentCount(100);
    }
}
