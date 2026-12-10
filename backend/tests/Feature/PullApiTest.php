<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PullApiTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SECRET = 'dev-device-secret-gacha-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);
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

        $this->withToken($token)
            ->postJson('/api/v1/me/signers', [
                'chain_id' => 84532,
                'signer_address' => '0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE',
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
            ->assertJsonPath('data.typed_data.primaryType', 'PullAuthorization');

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

        $dummySig = '0x'.str_repeat('ab', 64).'1b';

        // Confirm without sufficient balance -> 409 INSUFFICIENT_BALANCE
        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $dummySig,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        // Fund wallet directly in test setup then confirm -> 202 RESERVED + outbox queued
        Wallet::query()->where('user_id', $user->id)->update(['available_balance' => 25000]);

        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $dummySig,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'RESERVED');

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
