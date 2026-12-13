<?php

namespace Tests\Feature;

use App\Models\PaymentOrder;
use App\Models\PaymentWebhookEvent;
use App\Models\WalletLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MidtransIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_SERVER_KEY = 'SB-Mid-server-TEST-KEY-12345';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.midtrans.is_production', false);
        Config::set('services.midtrans.server_key', self::TEST_SERVER_KEY);
        Config::set('services.midtrans.signature_secret_key', self::TEST_SERVER_KEY);
        Config::set('services.midtrans.webhook_server_key', '');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', false);
        Config::set('services.midtrans.core_api_base_url', 'https://api.sandbox.midtrans.com');
    }

    private function registerUser(string $email = 'player@example.com'): string
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Player Test',
            'email' => $email,
            'password' => 'secret1234',
        ]);

        $res->assertStatus(201);

        return (string) $res->json('data.token');
    }

    public function test_qris_topup_creation_idempotency_and_float_rejection(): void
    {
        $token = $this->registerUser();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-qris-001',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-11 00:30:00',
                'actions' => [
                    [
                        'name' => 'generate-qr-code',
                        'method' => 'GET',
                        'url' => 'https://api.sandbox.midtrans.com/v2/qris/qr-code-001',
                    ],
                ],
            ], 201),
        ]);

        // Float amount rejected
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-float-1')
            ->postJson('/api/v1/topups', [
                'amount' => 10000.5,
                'payment_method' => 'qris',
            ])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Create QRIS order
        $createRes = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-req-001')
            ->postJson('/api/v1/topups', [
                'amount' => 50000,
                'payment_method' => 'qris',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.amount', 50000)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.payment_method', 'qris')
            ->assertJsonPath(
                'data.payment_details.qr_code_url',
                'https://api.sandbox.midtrans.com/v2/qris/qr-code-001',
            );

        $orderId = (string) $createRes->json('data.order_id');

        // Same Idempotency-Key + same payload returns existing order without re-charging
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-req-001')
            ->postJson('/api/v1/topups', [
                'amount' => 50000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.order_id', $orderId);

        Http::assertSentCount(1);

        // Same Idempotency-Key + different payload -> 409 IDEMPOTENCY_CONFLICT
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-req-001')
            ->postJson('/api/v1/topups', [
                'amount' => 75000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // Wallet must NOT be credited before webhook verification
        $this->withToken($token)
            ->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 0);

        // Another user cannot view this order
        $otherToken = $this->registerUser('other@example.com');
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)
            ->getJson("/api/v1/topups/{$orderId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'NOT_AUTHORIZED');
    }

    public function test_va_topup_encrypts_details_and_rejects_invalid_webhook_signature(): void
    {
        $token = $this->registerUser();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-va-001',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-11 01:00:00',
                'va_numbers' => [
                    ['bank' => 'bca', 'va_number' => '80880000123456'],
                ],
            ], 201),
        ]);

        $res = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-va-001')
            ->postJson('/api/v1/topups', [
                'amount' => 25000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.payment_details.bank_code', 'bca')
            ->assertJsonPath('data.payment_details.va_number', '80880000123456');

        $orderId = (string) $res->json('data.order_id');
        $order = PaymentOrder::query()->where('order_id', $orderId)->firstOrFail();

        // Stored payload must be encrypted (raw VA number should not appear in ciphertext)
        $this->assertNotEmpty($order->payment_details_encrypted);
        $this->assertStringNotContainsString('80880000123456', (string) $order->payment_details_encrypted);

        // Forged webhook signature rejected with 403
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'mid-tx-va-001',
            'signature_key' => 'deadbeef-invalid',
        ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'NOT_AUTHORIZED');

        $this->withToken($token)
            ->getJson('/api/v1/wallet')
            ->assertJsonPath('data.available_balance', 0);
    }

    public function test_webhook_replay_35_times_credits_wallet_exactly_once(): void
    {
        $token = $this->registerUser();

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_ends_with($url, '/v2/charge')) {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'mid-tx-replay-001',
                    'transaction_status' => 'pending',
                    'actions' => [
                        [
                            'name' => 'generate-qr-code',
                            'method' => 'GET',
                            'url' => 'https://api.sandbox.midtrans.com/v2/qris/qr-replay-001',
                        ],
                    ],
                ], 201);
            }

            if (preg_match('#/v2/([^/]+)/status$#', $url, $matches) === 1) {
                return Http::response([
                    'status_code' => '200',
                    'order_id' => $matches[1],
                    'transaction_id' => 'mid-tx-replay-001',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                    'gross_amount' => '50000.00',
                ], 200);
            }

            return Http::response([], 404);
        });

        $createRes = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-replay-001')
            ->postJson('/api/v1/topups', [
                'amount' => 50000,
                'payment_method' => 'qris',
            ]);

        $createRes->assertStatus(201);
        $orderId = (string) $createRes->json('data.order_id');

        $grossAmount = '50000.00';
        $statusCode = '200';
        $signatureKey = hash('sha512', $orderId.$statusCode.$grossAmount.self::TEST_SERVER_KEY);

        $webhookPayload = [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'transaction_id' => 'mid-tx-replay-001',
            'payment_type' => 'qris',
            'fraud_status' => 'accept',
            'signature_key' => $signatureKey,
        ];

        // Technical Acceptance Test #1: Replay same webhook >= 30 times
        for ($i = 1; $i <= 35; $i++) {
            $res = $this->postJson('/api/v1/webhooks/midtrans', $webhookPayload);
            $res->assertOk()
                ->assertJsonPath('data.order_id', $orderId)
                ->assertJsonPath('data.status', 'SETTLED')
                ->assertJsonPath('data.already_processed', $i > 1);
        }

        // Exactly 1 TOPUP_CREDIT ledger row and 50,000 IDR balance
        $this->assertSame(1, WalletLedger::query()->where('entry_type', WalletLedger::TYPE_TOPUP_CREDIT)->count());
        $this->assertSame(1, PaymentWebhookEvent::query()->where('order_id', $orderId)->count());

        $event = PaymentWebhookEvent::query()->where('order_id', $orderId)->firstOrFail();
        $this->assertTrue($event->signature_valid);
        $this->assertTrue($event->status_api_verified);
        $this->assertArrayNotHasKey('signature_key', $event->sanitized_payload ?? []);

        $this->withToken($token)
            ->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 50000)
            ->assertJsonPath('data.reserved_balance', 0);
    }

    public function test_returns_503_when_midtrans_server_key_missing_or_provider_down(): void
    {
        $token = $this->registerUser();
        Config::set('services.midtrans.server_key', '');

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-unconfigured')
            ->postJson('/api/v1/topups', [
                'amount' => 10000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'DEPENDENCY_UNAVAILABLE');

        // Verify failed CREATING slot was cleaned up so retrying once configured succeeds cleanly
        $this->assertDatabaseMissing('payment_orders', [
            'idempotency_key' => 'topup-unconfigured',
        ]);

        Config::set('services.midtrans.server_key', self::TEST_SERVER_KEY);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-retry-001',
                'transaction_status' => 'pending',
                'actions' => [
                    [
                        'name' => 'generate-qr-code',
                        'method' => 'GET',
                        'url' => 'https://api.sandbox.midtrans.com/v2/qris/qr-retry-001',
                    ],
                ],
            ], 201),
        ]);

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-unconfigured')
            ->postJson('/api/v1/topups', [
                'amount' => 10000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(201);
    }

    public function test_concurrent_inflight_idempotency_slot_rejects_second_charge(): void
    {
        $token = $this->registerUser('inflight@example.com');
        $user = \App\Models\User::query()->where('email', 'inflight@example.com')->firstOrFail();
        $wallet = \App\Models\Wallet::query()->firstOrCreate(
            ['user_id' => $user->id, 'currency' => 'IDR'],
            ['available_balance' => 0, 'reserved_balance' => 0, 'version' => 0],
        );

        // Simulate an active in-flight slot already claimed by concurrent request #1
        PaymentOrder::query()->create([
            'order_id' => 'GCH-INFLIGHT-001',
            'idempotency_key' => 'topup-race-001',
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'provider' => 'MIDTRANS',
            'payment_method' => 'qris',
            'bank_code' => null,
            'amount' => 25000,
            'currency' => 'IDR',
            'local_status' => 'CREATING',
        ]);

        Http::fake();

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-race-001')
            ->postJson('/api/v1/topups', [
                'amount' => 25000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_IN_FLIGHT');

        Http::assertNothingSent();
    }

    public function test_ambiguous_charge_failure_reconciles_existing_charge_without_duplicate(): void
    {
        $token = $this->registerUser('ambig-recover@example.com');

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if (str_ends_with($request->url(), '/v2/charge')) {
                return Http::response(['status_message' => 'Gateway timeout'], 504);
            }

            if (preg_match('#/v2/([^/]+)/status$#', $request->url(), $m) === 1) {
                return Http::response([
                    'status_code' => '201',
                    'order_id' => $m[1],
                    'transaction_id' => 'mid-tx-recovered-001',
                    'transaction_status' => 'pending',
                    'expiry_time' => '2026-12-11 04:00:00',
                    'va_numbers' => [
                        ['bank' => 'bca', 'va_number' => '8001122334455'],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $res = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-ambig-recover')
            ->postJson('/api/v1/topups', [
                'amount' => 45000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.payment_details.va_number', '8001122334455');

        $this->assertDatabaseHas('payment_orders', [
            'idempotency_key' => 'topup-ambig-recover',
            'local_status' => 'PENDING',
            'provider_transaction_id' => 'mid-tx-recovered-001',
        ]);
    }

    public function test_ambiguous_charge_failure_confirmed_404_allows_safe_retry(): void
    {
        $token = $this->registerUser('ambig-404@example.com');
        $attempt = 0;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$attempt) {
            if (str_ends_with($request->url(), '/v2/charge')) {
                $attempt++;
                if ($attempt === 1) {
                    return Http::response(['status_message' => 'Upstream 502'], 502);
                }

                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'mid-tx-after-404',
                    'transaction_status' => 'pending',
                    'actions' => [
                        [
                            'name' => 'generate-qr-code',
                            'method' => 'GET',
                            'url' => 'https://api.sandbox.midtrans.com/v2/qris/qr-after-404',
                        ],
                    ],
                ], 201);
            }

            if (preg_match('#/v2/([^/]+)/status$#', $request->url()) === 1) {
                return Http::response([
                    'status_code' => '404',
                    'status_message' => "Transaction doesn't exist.",
                ], 404);
            }

            return Http::response([], 404);
        });

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-ambig-404')
            ->postJson('/api/v1/topups', [
                'amount' => 15000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(503);

        $this->assertDatabaseMissing('payment_orders', [
            'idempotency_key' => 'topup-ambig-404',
        ]);

        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-ambig-404')
            ->postJson('/api/v1/topups', [
                'amount' => 15000,
                'payment_method' => 'qris',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'PENDING');
    }

    public function test_ambiguous_charge_with_unreachable_status_preserves_unknown_order_and_reconciles_later(): void
    {
        $token = $this->registerUser('ambig-unknown@example.com');
        $providerDown = true;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$providerDown) {
            if ($providerDown) {
                return Http::response(['status_message' => 'Service unavailable'], 503);
            }

            if (preg_match('#/v2/([^/]+)/status$#', $request->url(), $m) === 1) {
                return Http::response([
                    'status_code' => '201',
                    'order_id' => $m[1],
                    'transaction_id' => 'mid-tx-later-reconciled',
                    'transaction_status' => 'pending',
                    'va_numbers' => [
                        ['bank' => 'bni', 'va_number' => '98811223344'],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        // Both /charge and /status fail -> order MUST be preserved in UNKNOWN_PROVIDER_STATE
        $first = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-ambig-unknown')
            ->postJson('/api/v1/topups', [
                'amount' => 30000,
                'payment_method' => 'va',
                'bank_code' => 'bni',
            ]);
        $first->assertStatus(503)->assertJsonPath('error.provider_state_unknown', true);
        $preservedOrderId = (string) $first->json('error.order_id');
        $this->assertNotEmpty($preservedOrderId);

        $this->assertDatabaseHas('payment_orders', [
            'order_id' => $preservedOrderId,
            'local_status' => 'UNKNOWN_PROVIDER_STATE',
        ]);

        // While provider still down, retry must NOT issue a new /v2/charge
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-ambig-unknown')
            ->postJson('/api/v1/topups', [
                'amount' => 30000,
                'payment_method' => 'va',
                'bank_code' => 'bni',
            ])
            ->assertStatus(503)
            ->assertJsonPath('error.order_id', $preservedOrderId)
            ->assertJsonPath('error.provider_state_unknown', true);

        // Once Midtrans status endpoint recovers, GET /topups/{order_id} reconciles it cleanly
        $providerDown = false;
        $this->withToken($token)
            ->getJson("/api/v1/topups/{$preservedOrderId}")
            ->assertOk()
            ->assertJsonPath('data.order_id', $preservedOrderId)
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.payment_details.va_number', '98811223344');
    }

    public function test_qris_response_exposes_canonical_payment_details_with_qr_string_and_expiry(): void
    {
        $ownerToken = $this->registerUser('qris-owner@example.com');
        $otherToken = $this->registerUser('qris-other@example.com');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-qris-canonical',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-13 15:00:00',
                'qr_string' => '00020101021226620014ID.CO.GOPAY.WWW01189360091431234567890215MID1234567890120303UME51440014ID.CO.QRIS.WWW0215ID10200000000010303UME5204581253033605405200005802ID5911KAPSULCHAIN6007JAKARTA61051219062070703A016304ABCD',
                'actions' => [
                    [
                        'name' => 'generate-qr-code-v2',
                        'method' => 'GET',
                        'url' => 'https://api.sandbox.midtrans.com/v2/qris/qr-canonical-001',
                    ],
                ],
            ], 201),
        ]);

        $res = $this->withToken($ownerToken)
            ->withHeader('Idempotency-Key', 'topup-qris-canonical-001')
            ->postJson('/api/v1/topups', [
                'amount' => 20000,
                'payment_method' => 'qris',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.payment_method', 'qris')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.payment_details.qr_code_url', 'https://api.sandbox.midtrans.com/v2/qris/qr-canonical-001')
            ->assertJsonPath('data.payment_details.expires_at', '2026-12-13 15:00:00');

        $this->assertNotEmpty($res->json('data.order_id'));
        $this->assertStringStartsWith('00020101', (string) $res->json('data.payment_details.qr_string'));

        $orderId = (string) $res->json('data.order_id');

        $this->withToken($ownerToken)
            ->getJson("/api/v1/topups/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.payment_details.qr_code_url', 'https://api.sandbox.midtrans.com/v2/qris/qr-canonical-001')
            ->assertJsonPath('data.payment_details.expires_at', '2026-12-13 15:00:00');

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)
            ->getJson("/api/v1/topups/{$orderId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'NOT_AUTHORIZED');
    }

    public function test_va_response_exposes_canonical_payment_details_with_bank_code_va_number_and_expiry(): void
    {
        $ownerToken = $this->registerUser('va-owner@example.com');
        $otherToken = $this->registerUser('va-other@example.com');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-va-canonical',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-13 16:00:00',
                'va_numbers' => [
                    ['bank' => 'bni', 'va_number' => '9881234567890123'],
                ],
            ], 201),
        ]);

        $res = $this->withToken($ownerToken)
            ->withHeader('Idempotency-Key', 'topup-va-canonical-001')
            ->postJson('/api/v1/topups', [
                'amount' => 50000,
                'payment_method' => 'va',
                'bank_code' => 'bni',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.payment_method', 'va')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.payment_details.bank_code', 'bni')
            ->assertJsonPath('data.payment_details.va_number', '9881234567890123')
            ->assertJsonPath('data.payment_details.expires_at', '2026-12-13 16:00:00');

        $orderId = (string) $res->json('data.order_id');
        $this->assertNotEmpty($orderId);

        $this->withToken($ownerToken)
            ->getJson("/api/v1/topups/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.payment_details.bank_code', 'bni')
            ->assertJsonPath('data.payment_details.va_number', '9881234567890123')
            ->assertJsonPath('data.payment_details.expires_at', '2026-12-13 16:00:00');

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)
            ->getJson("/api/v1/topups/{$orderId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'NOT_AUTHORIZED');
    }

    public function test_webhook_supports_separate_webhook_server_key_and_stores_rejected_status(): void
    {
        $token = $this->registerUser('dual-key@example.com');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-dual-001',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-14 18:00:00',
                'va_numbers' => [['bank' => 'bca', 'va_number' => '23808111222333']],
            ], 201),
            'https://api.sandbox.midtrans.com/v2/*/status' => function ($request) {
                preg_match('#/v2/([^/]+)/status#', $request->url(), $m);

                return Http::response([
                    'status_code' => '200',
                    'order_id' => $m[1] ?? '',
                    'gross_amount' => '10000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                ], 200);
            },
        ]);

        $orderId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-dual-001')
            ->postJson('/api/v1/topups', [
                'amount' => 10000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ])
            ->assertStatus(201)
            ->json('data.order_id');

        Config::set('services.midtrans.signature_secret_key', 'Mid-sig-SECRET-KEY-2026');
        Config::set('services.midtrans.webhook_server_key', 'Mid-server-LEGACY-WEBHOOK-KEY');

        // Invalid signature stores 26-char REJECTED_INVALID_SIGNATURE cleanly
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-sig',
        ])->assertStatus(403);

        $this->assertDatabaseHas('payment_webhook_events', [
            'order_id' => $orderId,
            'processing_status' => 'REJECTED_INVALID_SIGNATURE',
        ]);

        // Valid webhook signed with MIDTRANS_SIGNATURE_SECRET_KEY settles order & credits wallet once
        $validSig = hash('sha512', $orderId.'20010000.00Mid-sig-SECRET-KEY-2026');
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertOk()->assertJsonPath('data.status', 'SETTLED');
    }

    public function test_webhook_supports_deprecated_webhook_server_key_fallback_while_core_api_uses_server_key(): void
    {
        $token = $this->registerUser('legacy-fallback@example.com');

        Config::set('services.midtrans.server_key', 'SB-Mid-server-CORE-API-KEY');
        Config::set('services.midtrans.signature_secret_key', '');
        Config::set('services.midtrans.webhook_server_key', 'Mid-server-LEGACY-ONLY');

        $expectedAuth = 'Basic '.base64_encode('SB-Mid-server-CORE-API-KEY:');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => function ($request) use ($expectedAuth) {
                $this->assertSame($expectedAuth, $request->header('Authorization')[0] ?? null);

                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'mid-tx-legacy-001',
                    'transaction_status' => 'pending',
                    'expiry_time' => '2026-12-14 18:00:00',
                    'va_numbers' => [['bank' => 'bca', 'va_number' => '23808111222444']],
                ], 201);
            },
            'https://api.sandbox.midtrans.com/v2/*/status' => function ($request) use ($expectedAuth) {
                $this->assertSame($expectedAuth, $request->header('Authorization')[0] ?? null);
                preg_match('#/v2/([^/]+)/status#', $request->url(), $m);

                return Http::response([
                    'status_code' => '200',
                    'order_id' => $m[1] ?? '',
                    'gross_amount' => '15000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                ], 200);
            },
        ]);

        $orderId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-legacy-001')
            ->postJson('/api/v1/topups', [
                'amount' => 15000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ])
            ->assertStatus(201)
            ->json('data.order_id');

        // Legacy MIDTRANS_WEBHOOK_SERVER_KEY fallback still verifies SHA512 signature
        $legacySig = hash('sha512', $orderId.'20015000.00Mid-server-LEGACY-ONLY');
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '15000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $legacySig,
        ])->assertOk()->assertJsonPath('data.status', 'SETTLED');
    }

    public function test_webhook_signature_key_precedence_and_explicit_server_key_fallback_matrix(): void
    {
        $token = $this->registerUser('precedence-matrix@example.com');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-tx-prec-001',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-14 18:00:00',
                'va_numbers' => [['bank' => 'bca', 'va_number' => '23808111222555']],
            ], 201),
            'https://api.sandbox.midtrans.com/v2/*/status' => function ($request) {
                preg_match('#/v2/([^/]+)/status#', $request->url(), $m);

                return Http::response([
                    'status_code' => '200',
                    'order_id' => $m[1] ?? '',
                    'gross_amount' => '20000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                ], 200);
            },
        ]);

        // Order A: signature_secret_key active (even with fallback flag=true) rejects legacy & server keys
        $orderA = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-prec-a')
            ->postJson('/api/v1/topups', [
                'amount' => 20000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ])
            ->assertStatus(201)
            ->json('data.order_id');

        Config::set('services.midtrans.server_key', 'SB-Mid-server-CORE-ONLY');
        Config::set('services.midtrans.signature_secret_key', 'Mid-sig-PRIMARY-2026');
        Config::set('services.midtrans.webhook_server_key', 'Mid-server-LEGACY-KEY');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', true);

        // Scenario 3 & 8: Legacy Webhook Key rejected when Signature Secret Key is configured
        $legacySigA = hash('sha512', $orderA.'20020000.00Mid-server-LEGACY-KEY');
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderA,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $legacySigA,
        ])->assertStatus(403);

        // Scenario 4 & 8: Server Key rejected when Signature Secret Key is configured
        $serverSigA = hash('sha512', $orderA.'20020000.00SB-Mid-server-CORE-ONLY');
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderA,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $serverSigA,
        ])->assertStatus(403);

        // Wallet unchanged after rejected webhooks
        $this->withToken($token)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.available_balance', 0);

        // Scenario 1 & 10: Signature Secret Key accepted & replay is idempotent
        $primarySigA = hash('sha512', $orderA.'20020000.00Mid-sig-PRIMARY-2026');
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderA,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $primarySigA,
        ])->assertOk()->assertJsonPath('data.status', 'SETTLED');

        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderA,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $primarySigA,
        ])->assertOk()->assertJsonPath('data.already_processed', true);

        $this->withToken($token)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.available_balance', 20000);

        // Order B: No signature_secret_key and no webhook_server_key -> server_key fallback gated by flag
        $orderB = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'topup-prec-b')
            ->postJson('/api/v1/topups', [
                'amount' => 20000,
                'payment_method' => 'va',
                'bank_code' => 'bca',
            ])
            ->assertStatus(201)
            ->json('data.order_id');

        Config::set('services.midtrans.signature_secret_key', '');
        Config::set('services.midtrans.webhook_server_key', '');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', false);

        $serverSigB = hash('sha512', $orderB.'20020000.00SB-Mid-server-CORE-ONLY');

        // Scenario 6: Rejected when allow_server_key_webhook_fallback=false
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderB,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $serverSigB,
        ])->assertStatus(403);

        // Scenario 7: Accepted when allow_server_key_webhook_fallback=true and no other keys exist
        Config::set('services.midtrans.allow_server_key_webhook_fallback', true);
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderB,
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $serverSigB,
        ])->assertOk()->assertJsonPath('data.status', 'SETTLED');

        $this->withToken($token)->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('data.available_balance', 40000);
        $this->assertSame(2, WalletLedger::query()->where('entry_type', 'TOPUP_CREDIT')->count());
    }
}
