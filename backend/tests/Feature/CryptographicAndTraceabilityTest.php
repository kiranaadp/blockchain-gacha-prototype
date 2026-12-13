<?php

namespace Tests\Feature;

use App\Models\DrawRecord;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\PaymentOrder;
use App\Models\Pull;
use App\Models\SignerChallenge;
use App\Models\User;
use App\Models\UserSigner;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\ViemBlockchainRelayer;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CryptographicAndTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    // Deterministic test-only Hardhat fixture keys (NEVER used in production)
    private const PLAYER_KEY = '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
    private const PLAYER_ADDR = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
    private const ATTACKER_KEY = '0x8b3a350cf5c34c9194ca85829a2df0ec3153be0318b5e2d3348e872092edffba';
    private const BACKEND_KEY = '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a';
    private const CONTRACT_ADDR = '0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281';
    private const DEVICE_SECRET = 'dev-device-secret-gacha-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);

        Config::set('services.blockchain.chain_id', 84532);
        Config::set('services.blockchain.contract_address', self::CONTRACT_ADDR);
        Config::set('services.blockchain.backend_signer_key', self::BACKEND_KEY);
        Config::set('services.midtrans.is_production', false);
        Config::set('services.midtrans.server_key', 'SB-Mid-server-PHASE3-TEST-KEY');
        Config::set('services.midtrans.signature_secret_key', 'SB-Mid-server-PHASE3-TEST-KEY');
        Config::set('services.midtrans.webhook_server_key', '');
        Config::set('services.midtrans.allow_server_key_webhook_fallback', false);
        Config::set('services.midtrans.core_api_base_url', 'https://api.sandbox.midtrans.com');
    }

    private function registerUserWithBalance(string $email, int $balance = 0): array
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Phase3 Player',
            'email' => $email,
            'password' => 'Password123!',
        ])->assertStatus(201);

        $token = (string) $res->json('data.token');
        $user = User::query()->where('email', $email)->firstOrFail();
        if ($balance > 0) {
            Wallet::query()->where('user_id', $user->id)->update(['available_balance' => $balance]);
        }

        return [$user, $token];
    }

    public function test_signer_ownership_cryptographic_negative_and_replay_matrix(): void
    {
        /** @var ViemBlockchainRelayer $relayer */
        $relayer = app(ViemBlockchainRelayer::class);

        [$owner, $ownerToken] = $this->registerUserWithBalance('signer-owner@example.com');
        [, $otherToken] = $this->registerUserWithBalance('signer-other@example.com');

        $challengeData = $this->withToken($ownerToken)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address='.self::PLAYER_ADDR)
            ->assertOk()
            ->json('data');

        $message = (string) $challengeData['message'];
        $validSig = (string) $relayer->signPersonalMessage(self::PLAYER_KEY, $message)['signature'];
        $attackerSig = (string) $relayer->signPersonalMessage(self::ATTACKER_KEY, $message)['signature'];

        // 1. Signature from different address -> rejected
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $attackerSig,
        ])->assertStatus(422);

        // 2. Tampered 1 character in signature -> rejected
        $lastChar = substr($validSig, -1);
        $flippedChar = $lastChar === 'a' ? 'b' : 'a';
        $tamperedSig = substr($validSig, 0, -1).$flippedChar;
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $tamperedSig,
        ])->assertStatus(422);

        // 3. Signature signed over wrong challenge -> rejected
        $wrongMsgSig = (string) $relayer->signPersonalMessage(self::PLAYER_KEY, $message.' tampered')['signature'];
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $wrongMsgSig,
        ])->assertStatus(422);

        // 4. Challenge belonging to a different user -> rejected
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $validSig,
        ])->assertStatus(422);

        // 5. Mismatched chain_id -> rejected
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 1,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $validSig,
        ])->assertStatus(422);

        // 6. Mismatched signer_address -> rejected
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => '0x3C44CdDdB6a900fa2b585dd299e03d12FA4293BC',
            'message' => $message,
            'signature' => $validSig,
        ])->assertStatus(422);

        // 7. Malformed signature format -> rejected
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => '0x1234',
        ])->assertStatus(422);

        // Ensure no invalid signer was saved
        $this->assertSame(0, UserSigner::query()->where('user_id', $owner->id)->count());

        // 8. Expired challenge -> rejected
        $expiredChallenge = $this->withToken($ownerToken)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address='.self::PLAYER_ADDR)
            ->assertOk()
            ->json('data');
        SignerChallenge::query()
            ->where('nonce', $expiredChallenge['nonce'])
            ->update(['expires_at' => now()->subMinute()]);
        $expiredSig = (string) $relayer->signPersonalMessage(self::PLAYER_KEY, (string) $expiredChallenge['message'])['signature'];
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $expiredChallenge['message'],
            'signature' => $expiredSig,
        ])->assertStatus(422);

        // 9. Valid signature succeeds
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $validSig,
        ])->assertStatus(201);

        $this->assertSame(1, UserSigner::query()->where('user_id', $owner->id)->count());

        // 10. Consumed challenge cannot be replayed
        $this->withToken($ownerToken)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $message,
            'signature' => $validSig,
        ])->assertStatus(422);

        $this->assertSame(1, UserSigner::query()->where('user_id', $owner->id)->count());
    }

    public function test_eip712_pull_confirmation_cryptographic_matrix_and_traceability(): void
    {
        /** @var ViemBlockchainRelayer $relayer */
        $relayer = app(ViemBlockchainRelayer::class);

        [$user, $token] = $this->registerUserWithBalance('eip712-player@example.com', 50000);

        $challenge = (string) $this->withToken($token)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address='.self::PLAYER_ADDR)
            ->assertOk()
            ->json('data.message');
        $linkSig = (string) $relayer->signPersonalMessage(self::PLAYER_KEY, $challenge)['signature'];
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $challenge,
            'signature' => $linkSig,
        ])->assertStatus(201);

        $nonce = (string) $this->withHeader('X-Device-Auth', self::DEVICE_SECRET)
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(201)
            ->json('nonce');

        $prep = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'phase3-eip712-001')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ])->assertStatus(201);

        $pullId = (string) $prep->json('data.pull_id');
        $typedData = $prep->json('data.typed_data');
        $this->assertSame(84532, $typedData['domain']['chainId']);
        $this->assertSame(strtolower(self::CONTRACT_ADDR), strtolower($typedData['domain']['verifyingContract']));
        $this->assertSame($pullId, $typedData['message']['pullId']);

        /** @var Pull $pull */
        $pull = Pull::query()->where('pull_id', $pullId)->firstOrFail();
        $baseAuth = [
            'pullId' => $pull->pull_id,
            'player' => $pull->player_address,
            'machineId' => 'GACHA-001',
            'machineNonce' => $pull->machine_nonce,
            'configVersion' => $pull->config_version,
            'priceIdr' => $pull->price_idr,
            'deadline' => $pull->request_deadline->getTimestamp(),
        ];

        // 1. Signature by wrong signer -> rejected (422)
        Config::set('services.blockchain.backend_signer_key', self::ATTACKER_KEY);
        $wrongSignerSig = (string) $relayer->signAuthorization($baseAuth, null, true)['backend_signature'];
        Config::set('services.blockchain.backend_signer_key', self::BACKEND_KEY);
        $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
            'player_signature' => $wrongSignerSig,
        ])->assertStatus(422);

        // 2. Tampered pullId / machineId / configVersion -> rejected (422)
        Config::set('services.blockchain.backend_signer_key', self::PLAYER_KEY);
        $tamperedPullSig = (string) $relayer->signAuthorization(array_merge($baseAuth, ['pullId' => '0x'.str_repeat('aa', 32)]), null, true)['backend_signature'];
        $tamperedMachineSig = (string) $relayer->signAuthorization(array_merge($baseAuth, ['machineId' => 'GACHA-999']), null, true)['backend_signature'];
        $tamperedConfigSig = (string) $relayer->signAuthorization(array_merge($baseAuth, ['configVersion' => 99]), null, true)['backend_signature'];

        // 3. Different chainId or verifyingContract -> rejected (422)
        Config::set('services.blockchain.chain_id', 1);
        $wrongChainSig = (string) $relayer->signAuthorization($baseAuth, null, true)['backend_signature'];
        Config::set('services.blockchain.chain_id', 84532);

        Config::set('services.blockchain.contract_address', '0x1111111111111111111111111111111111111111');
        $wrongContractSig = (string) $relayer->signAuthorization($baseAuth, null, true)['backend_signature'];
        Config::set('services.blockchain.contract_address', self::CONTRACT_ADDR);

        $validPlayerSig = (string) $relayer->signAuthorization($baseAuth, null, true)['backend_signature'];
        Config::set('services.blockchain.backend_signer_key', self::BACKEND_KEY);

        foreach ([$tamperedPullSig, $tamperedMachineSig, $tamperedConfigSig, $wrongChainSig, $wrongContractSig] as $badSig) {
            $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $badSig,
            ])->assertStatus(422);
        }

        // 4. Malformed signature -> rejected (422)
        $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
            'player_signature' => '0xnotvalid',
        ])->assertStatus(422);

        // 5. Valid player signature succeeds -> RESERVED
        $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
            'player_signature' => $validPlayerSig,
        ])->assertStatus(202)->assertJsonPath('data.status', 'RESERVED');

        // 6. Replay confirmation on already RESERVED pull -> 409 CONFLICT
        $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
            'player_signature' => $validPlayerSig,
        ])->assertStatus(409);

        // 7. Traceability check across DB, Receipt, History, Result, and Public Audit (pending state)
        $this->actingAs($user)->get("/pulls/{$pullId}/receipt")->assertOk()->assertSee($pullId);
        $this->actingAs($user)->get('/history')->assertOk()->assertSee($pullId);
        $this->actingAs($user)->get("/pulls/{$pullId}/result")->assertOk()->assertSee('RESERVED')->assertSee('NOT_STARTED');
        $this->get('/verify?pullId='.$pullId)->assertOk()->assertSee('Menunggu On-Chain')->assertSee($pullId);
        $this->getJson("/api/v1/pulls/{$pullId}/audit")
            ->assertOk()
            ->assertJsonPath('data.pull_id', $pullId)
            ->assertJsonPath('data.pull_status', 'RESERVED')
            ->assertJsonPath('data.draw_record', null);
    }

    public function test_expired_pull_confirmation_is_rejected(): void
    {
        /** @var ViemBlockchainRelayer $relayer */
        $relayer = app(ViemBlockchainRelayer::class);
        [$user, $token] = $this->registerUserWithBalance('expired-pull@example.com', 50000);

        $challenge = (string) $this->withToken($token)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address='.self::PLAYER_ADDR)
            ->assertOk()
            ->json('data.message');
        $linkSig = (string) $relayer->signPersonalMessage(self::PLAYER_KEY, $challenge)['signature'];
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => self::PLAYER_ADDR,
            'message' => $challenge,
            'signature' => $linkSig,
        ])->assertStatus(201);

        $nonce = (string) $this->withHeader('X-Device-Auth', self::DEVICE_SECRET)
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(201)
            ->json('nonce');

        $prep = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'phase3-expired-001')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ])->assertStatus(201);

        $pullId = (string) $prep->json('data.pull_id');
        /** @var Pull $pull */
        $pull = Pull::query()->where('pull_id', $pullId)->firstOrFail();

        Config::set('services.blockchain.backend_signer_key', self::PLAYER_KEY);
        $sig = (string) $relayer->signAuthorization([
            'pullId' => $pull->pull_id,
            'player' => $pull->player_address,
            'machineId' => 'GACHA-001',
            'machineNonce' => $pull->machine_nonce,
            'configVersion' => $pull->config_version,
            'priceIdr' => $pull->price_idr,
            'deadline' => $pull->request_deadline->getTimestamp(),
        ], null, true)['backend_signature'];
        Config::set('services.blockchain.backend_signer_key', self::BACKEND_KEY);

        $pull->update(['request_deadline' => now()->subMinute()]);

        $this->withToken($token)->postJson("/api/v1/pulls/{$pullId}/confirm", [
            'player_signature' => $sig,
        ])->assertStatus(409);
    }

    public function test_midtrans_webhook_security_and_ledger_consistency_matrix(): void
    {
        [$user, $token] = $this->registerUserWithBalance('webhook-sec@example.com');

        $statusMode = 'unavailable';

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'mid-sec-001',
                'transaction_status' => 'pending',
                'expiry_time' => '2026-12-13 18:00:00',
                'actions' => [[
                    'name' => 'generate-qr-code',
                    'method' => 'GET',
                    'url' => 'https://api.sandbox.midtrans.com/v2/qris/sec-001',
                ]],
            ], 201),
            'https://api.sandbox.midtrans.com/v2/*/status' => function ($request) use (&$statusMode) {
                if ($statusMode === 'unavailable') {
                    return Http::response(['message' => 'upstream down'], 500);
                }
                preg_match('#/v2/([^/]+)/status#', $request->url(), $m);
                $oid = $m[1] ?? '';

                return match ($statusMode) {
                    'bad_amount' => Http::response([
                        'status_code' => '200',
                        'order_id' => $oid,
                        'gross_amount' => '99999.00',
                        'currency' => 'IDR',
                        'transaction_status' => 'settlement',
                    ], 200),
                    'bad_currency' => Http::response([
                        'status_code' => '200',
                        'order_id' => $oid,
                        'gross_amount' => '25000.00',
                        'currency' => 'USD',
                        'transaction_status' => 'settlement',
                    ], 200),
                    default => Http::response([
                        'status_code' => '200',
                        'order_id' => $oid,
                        'gross_amount' => '25000.00',
                        'currency' => 'IDR',
                        'transaction_status' => 'settlement',
                    ], 200),
                };
            },
        ]);

        $orderId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'sec-topup-001')
            ->postJson('/api/v1/topups', ['amount' => 25000, 'payment_method' => 'qris'])
            ->assertStatus(201)
            ->json('data.order_id');

        $serverKey = 'SB-Mid-server-PHASE3-TEST-KEY';
        $validSig = hash('sha512', $orderId.'20025000.00'.$serverKey);

        // 1. Order not found -> 404
        $missingSig = hash('sha512', 'GCH-MISSING-99920025000.00'.$serverKey);
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => 'GCH-MISSING-999',
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $missingSig,
        ])->assertStatus(404);

        // 2. Invalid signature -> 403, balance stays 0
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'deadbeef',
        ])->assertStatus(403);

        // 3. Status API unavailable during reconciliation -> 503, balance stays 0
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertStatus(503);

        // 4. Mismatched amount from status API -> 409, balance stays 0
        $statusMode = 'bad_amount';
        $badAmtSig = hash('sha512', $orderId.'20099999.00'.$serverKey);
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '99999.00',
            'transaction_status' => 'settlement',
            'signature_key' => $badAmtSig,
        ])->assertStatus(409);

        // 5. Mismatched currency from status API -> 409, balance stays 0
        $statusMode = 'bad_currency';
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'currency' => 'USD',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertStatus(409);

        $wallet = Wallet::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(0, $wallet->available_balance);

        // 6. Valid settlement webhook + verified status API credits wallet exactly once
        $statusMode = 'ok';
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertOk();

        // 7. Duplicate/replay webhook does not credit again
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertOk();

        $wallet->refresh();
        $this->assertSame(25000, $wallet->available_balance);
        $this->assertSame(1, WalletLedger::query()->where('wallet_id', $wallet->id)->count());
    }
}
