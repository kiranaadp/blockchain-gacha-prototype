<?php

namespace Tests\Feature;

use App\Contracts\BlockchainRelayer;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class PullApiTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SECRET = 'dev-device-secret-gacha-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);

        Config::set('services.blockchain.chain_id', 84532);
        Config::set('services.blockchain.contract_address', '0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8');

        $this->app->instance(BlockchainRelayer::class, new class implements BlockchainRelayer {
            public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array
            {
                return [
                    'machine_id_bytes32' => '0x690afac1685603e9dd9c797a5ad1a2ee57bfed375240a8494aede21e849bbf18',
                    'typed_data_hash' => '0x'.hash('sha256', (string) $auth['pullId']),
                    'player_signature_valid' => $playerSignature !== null ? ! str_starts_with($playerSignature, '0x00') : null,
                    'backend_signature' => $signAsBackend ? '0x'.str_repeat('cd', 64).'1c' : null,
                ];
            }

            public function submitDraw(array $auth, string $playerSignature, string $backendSignature): array
            {
                return [];
            }

            public function recordRefund(string $pullId, int $amountIdr, string $ledgerEntryHash, string $reasonHash): array
            {
                return [];
            }

            public function syncDraw(string $pullId, ?int $fromBlock = null): array
            {
                return [];
            }

            public function cancelPendingDraw(string $pullId, string $reasonHash): array
            {
                return [];
            }

            public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array
            {
                return [
                    'valid' => ! str_starts_with($signature, '0x00'),
                    'recovered_address' => $expectedAddress,
                ];
            }
        });
    }

    public function test_pull_prepare_confirm_audit_and_nonce_single_use(): void
    {
        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Pull Player',
            'email' => 'pull@example.com',
            'password' => 'secret1234',
        ])->assertStatus(201);

        $token = (string) $reg->json('data.token');
        $user = User::query()->where('email', 'pull@example.com')->firstOrFail();

        $challenge = $this->withToken($token)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address=0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE')
            ->assertOk()
            ->json('data.message');

        $this->withToken($token)
            ->postJson('/api/v1/me/signers', [
                'chain_id' => 84532,
                'signer_address' => '0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE',
                'message' => $challenge,
                'signature' => '0x'.str_repeat('ab', 64).'1b',
            ])->assertStatus(201);

        // Machine issues QR nonce
        $sessionRes = $this->withHeader('X-Device-Auth', self::DEVICE_SECRET)
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(201);
        $nonce = (string) $sessionRes->json('nonce');

        // Prepare pull
        $prep = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'pull-req-001')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ]);

        $prep->assertStatus(201)
            ->assertJsonPath('data.price_idr', 10000)
            ->assertJsonPath('data.config_version', 1)
            ->assertJsonPath('data.typed_data.primaryType', 'PullAuthorization')
            ->assertJsonPath(
                'data.typed_data.message.machineId',
                '0x690afac1685603e9dd9c797a5ad1a2ee57bfed375240a8494aede21e849bbf18',
            );

        $pullId = (string) $prep->json('data.pull_id');

        // Reusing the same machine nonce with another pull fails with NONCE_USED_OR_EXPIRED
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'pull-req-002')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'NONCE_USED_OR_EXPIRED');

        // Invalid signature rejected with 422 SIGNATURE_INVALID before reserving wallet
        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => '0x'.str_repeat('00', 64).'1b',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIGNATURE_INVALID');

        $dummySig = '0x'.str_repeat('ab', 64).'1b';

        // Confirm without sufficient balance -> 409 INSUFFICIENT_BALANCE
        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $dummySig,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        // Fund wallet directly in test setup then confirm -> 202 RESERVED + backend_signature + outbox queued
        Wallet::query()->where('user_id', $user->id)->update(['available_balance' => 25000]);

        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $dummySig,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'RESERVED');

        $this->assertDatabaseHas('pulls', [
            'pull_id' => $pullId,
            'status' => 'RESERVED',
            'backend_signature' => '0x'.str_repeat('cd', 64).'1c',
        ]);
        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'available_balance' => 15000,
            'reserved_balance' => 10000,
        ]);
        $this->assertSame(1, WalletLedger::query()->where('entry_type', WalletLedger::TYPE_PULL_RESERVE)->count());
        $this->assertSame(1, OutboxMessage::query()->where('deduplication_key', "submit_draw:{$pullId}")->count());

        $this->withToken($token)
            ->getJson("/api/v1/pulls/{$pullId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'RESERVED');

        $this->getJson("/api/v1/pulls/{$pullId}/audit")
            ->assertOk()
            ->assertJsonPath('data.config_version', 1);
    }
}
