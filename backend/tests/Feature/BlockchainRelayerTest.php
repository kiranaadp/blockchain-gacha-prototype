<?php

namespace Tests\Feature;

use App\Contracts\BlockchainRelayer;
use App\Exceptions\BlockchainRelayerException;
use App\Models\DispenseJob;
use App\Models\DrawRecord;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Models\OutboxMessage;
use App\Models\Pull;
use App\Models\Refund;
use App\Models\User;
use App\Models\Wallet;
use App\Services\DispenseService;
use App\Services\ViemBlockchainRelayer;
use App\Services\WalletLedgerService;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class BlockchainRelayerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);

        Config::set('services.blockchain.chain_id', 84532);
        Config::set('services.blockchain.contract_address', '0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8');
    }

    public function test_viem_relayer_bridge_signs_and_verifies_real_eip712_pull_authorization(): void
    {
        // Deterministic test key for player & backend signer (not used on mainnet)
        $playerKey = '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
        $playerAddr = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
        $backendKey = '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a';

        Config::set('services.blockchain.backend_signer_key', $playerKey);

        /** @var ViemBlockchainRelayer $relayer */
        $relayer = app(ViemBlockchainRelayer::class);

        $auth = [
            'pullId' => '0x'.hash('sha256', 'bridge-pull-1'),
            'player' => $playerAddr,
            'machineId' => 'GACHA-001',
            'machineNonce' => '0x'.hash('sha256', 'bridge-nonce-1'),
            'configVersion' => 1,
            'priceIdr' => 10000,
            'deadline' => time() + 600,
        ];

        // Sign as player using real viem EIP-712
        $playerSigned = $relayer->signAuthorization($auth, null, false);
        $this->assertSame(
            '0x690afac1685603e9dd9c797a5ad1a2ee57bfed375240a8494aede21e849bbf18',
            $playerSigned['machine_id_bytes32'],
        );
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $playerSigned['typed_data_hash']);

        $playerSignedAsSigner = $relayer->signAuthorization($auth, null, true);
        $playerSig = (string) $playerSignedAsSigner['backend_signature'];
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{130}$/', $playerSig);

        // Verify player sig + sign as backend signer
        Config::set('services.blockchain.backend_signer_key', $backendKey);
        $verified = $relayer->signAuthorization($auth, $playerSig, true);

        $this->assertTrue($verified['player_signature_valid']);
        $this->assertSame(strtolower($playerAddr), strtolower((string) $verified['recovered_player']));
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{130}$/', (string) $verified['backend_signature']);

        // Tampered priceIdr fails verification
        $tampered = $auth;
        $tampered['priceIdr'] = 1;
        $tamperedCheck = $relayer->signAuthorization($tampered, $playerSig, false);
        $this->assertFalse($tamperedCheck['player_signature_valid']);

        // Malformed ECDSA signature cleanly returns player_signature_valid=false (never crashes)
        $malformedCheck = $relayer->signAuthorization($auth, '0x'.str_repeat('00', 64).'1b', false);
        $this->assertFalse($malformedCheck['player_signature_valid']);
    }

    public function test_pull_confirm_cryptographically_verifies_player_signature_and_generates_backend_signature(): void
    {
        $playerKey = '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
        $playerAddr = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
        $attackerKey = '0x8b3a350cf5c34c9194ca85829a2df0ec3153be0318b5e2d3348e872092edffba';
        $backendKey = '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a';

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Crypto Verifier',
            'email' => 'crypto@example.com',
            'password' => 'secret1234',
        ])->assertStatus(201);
        $token = (string) $reg->json('data.token');
        $user = User::query()->where('email', 'crypto@example.com')->firstOrFail();
        Wallet::query()->where('user_id', $user->id)->update(['available_balance' => 30000]);

        /** @var ViemBlockchainRelayer $relayer */
        $relayer = app(ViemBlockchainRelayer::class);

        $challenge = (string) $this->withToken($token)
            ->getJson("/api/v1/me/signers/challenge?chain_id=84532&signer_address={$playerAddr}")
            ->assertOk()
            ->json('data.message');

        // Reject signature from attacker when linking playerAddr
        $wrongSig = (string) $relayer->signPersonalMessage($attackerKey, $challenge)['signature'];
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => $playerAddr,
            'message' => $challenge,
            'signature' => $wrongSig,
        ])->assertStatus(422)->assertJsonPath('error.code', 'SIGNATURE_INVALID');

        // Valid EIP-191 ownership signature succeeds and consumes challenge
        $linkSig = (string) $relayer->signPersonalMessage($playerKey, $challenge)['signature'];
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => $playerAddr,
            'message' => $challenge,
            'signature' => $linkSig,
        ])->assertStatus(201);

        // Replaying the same consumed challenge must fail with CHALLENGE_REPLAYED
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => $playerAddr,
            'message' => $challenge,
            'signature' => $linkSig,
        ])->assertStatus(422)->assertJsonPath('error.code', 'CHALLENGE_REPLAYED');

        // Expired challenge must fail with CHALLENGE_EXPIRED
        $expiredChallengeRes = $this->withToken($token)
            ->getJson("/api/v1/me/signers/challenge?chain_id=84532&signer_address={$playerAddr}")
            ->assertOk();
        $expiredMsg = (string) $expiredChallengeRes->json('data.message');
        $expiredNonce = (string) $expiredChallengeRes->json('data.nonce');
        \App\Models\SignerChallenge::query()
            ->where('nonce', $expiredNonce)
            ->update(['expires_at' => now()->subMinute()]);
        $expiredSig = (string) $relayer->signPersonalMessage($playerKey, $expiredMsg)['signature'];
        $this->withToken($token)->postJson('/api/v1/me/signers', [
            'chain_id' => 84532,
            'signer_address' => $playerAddr,
            'message' => $expiredMsg,
            'signature' => $expiredSig,
        ])->assertStatus(422)->assertJsonPath('error.code', 'CHALLENGE_EXPIRED');

        $sessionRes = $this->withHeader('X-Device-Auth', 'dev-device-secret-gacha-001')
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(201);
        $nonce = (string) $sessionRes->json('nonce');

        $prep = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'crypto-prep-1')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ])->assertStatus(201);

        $pullId = (string) $prep->json('data.pull_id');
        $message = $prep->json('data.typed_data.message');

        Config::set('services.blockchain.backend_signer_key', $backendKey);

        // 1. Malformed all-zero ECDSA signature -> 422 SIGNATURE_INVALID
        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => '0x'.str_repeat('00', 64).'1b',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIGNATURE_INVALID');

        // 2. Wrong signer EIP-712 signature -> 422 SIGNATURE_INVALID
        Config::set('services.blockchain.backend_signer_key', $attackerKey);
        $attackerSig = (string) $relayer->signAuthorization($message, null, true)['backend_signature'];
        Config::set('services.blockchain.backend_signer_key', $backendKey);

        $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $attackerSig,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIGNATURE_INVALID');

        // Balance must remain untouched after invalid signatures
        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'available_balance' => 30000,
            'reserved_balance' => 0,
        ]);

        // 3. Genuine player EIP-712 signature -> 202 RESERVED with real backend_signature & typed_data_hash
        Config::set('services.blockchain.backend_signer_key', $playerKey);
        $playerSig = (string) $relayer->signAuthorization($message, null, true)['backend_signature'];
        Config::set('services.blockchain.backend_signer_key', $backendKey);

        $confirm = $this->withToken($token)
            ->postJson("/api/v1/pulls/{$pullId}/confirm", [
                'player_signature' => $playerSig,
            ]);

        $confirm->assertStatus(202)
            ->assertJsonPath('data.status', 'RESERVED');

        $savedPull = Pull::query()->where('pull_id', $pullId)->firstOrFail();
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{130}$/', (string) $savedPull->backend_signature);
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $savedPull->typed_data_hash);

        // Verify the saved backend_signature cryptographically recovers to $backendKey's address on the exact same EIP-712 message
        $backendVerify = $relayer->signAuthorization($message, $savedPull->backend_signature, false);
        $this->assertSame(
            '0x3c44cdddb6a900fa2b585dd299e03d12fa4293bc',
            strtolower((string) $backendVerify['recovered_player']),
        );
    }

    public function test_outbox_process_chain_relays_request_draw_syncs_vrf_and_records_refund(): void
    {
        $machine = Machine::query()->where('machine_code', 'GACHA-001')->firstOrFail();
        $user = User::query()->create([
            'public_id' => '33333333-3333-4333-8333-333333333333',
            'name' => 'Relayer Tester',
            'email' => 'relayer-test@example.com',
            'password' => 'secret1234',
            'status' => 'ACTIVE',
        ]);
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => 50000,
            'reserved_balance' => 0,
            'version' => 0,
        ]);

        $nonce = '0x'.hash('sha256', 'relayer-nonce-1');
        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'CLAIMED',
            'expires_at' => now()->addMinutes(5),
            'claimed_by_user_id' => $user->id,
        ]);

        $pullId = '0x'.hash('sha256', 'relayer-pull-1');
        app(WalletLedgerService::class)->reserveForPull($wallet->id, 10000, $pullId, "pull_reserve:{$pullId}");

        $pull = Pull::query()->create([
            'pull_id' => $pullId,
            'client_request_id' => 'req-relayer-1',
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'machine_id' => $machine->id,
            'machine_session_id' => $session->id,
            'machine_nonce' => $nonce,
            'machine_nonce_hash' => hash('sha256', $nonce),
            'config_version' => 1,
            'price_idr' => 10000,
            'player_address' => '0x70997970c51812dc3a010c7d01b50e0d17dc79c8',
            'status' => 'RESERVED',
            'player_signature' => '0x'.str_repeat('aa', 64).'1b',
            'backend_signature' => '0x'.str_repeat('bb', 64).'1c',
            'typed_data_hash' => '0x'.hash('sha256', 'typed-1'),
            'request_deadline' => now()->addMinutes(10),
            'reserved_at' => now(),
        ]);

        OutboxMessage::query()->create([
            'deduplication_key' => "submit_draw:{$pullId}",
            'aggregate_type' => 'PULL',
            'aggregate_id' => $pullId,
            'event_type' => 'SUBMIT_DRAW_ONCHAIN',
            'payload' => ['pull_id' => $pullId],
            'status' => 'PENDING',
            'available_at' => now(),
        ]);

        $fakeState = new class {
            public bool $failNextSubmit = true;
            public array $submittedDraws = [];
            public array $recordedRefunds = [];
        };

        $this->app->instance(BlockchainRelayer::class, new class($fakeState) implements BlockchainRelayer {
            public function __construct(private object $state) {}

            public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array
            {
                return [];
            }

            public function submitDraw(array $auth, string $playerSignature, string $backendSignature): array
            {
                if ($this->state->failNextSubmit) {
                    $this->state->failNextSubmit = false;
                    throw new BlockchainRelayerException('Simulated RPC timeout');
                }

                $this->state->submittedDraws[] = $auth['pullId'];

                return [
                    'already_submitted' => false,
                    'draw_status' => 1,
                    'vrf_request_id' => '9876543210123456789',
                    'config_hash' => '0xf3d365b833a29a26289b98e22723722b4d8c3e65524ff7542d59bf',
                    'tx_hash' => '0x'.hash('sha256', 'tx-request-draw-1'),
                    'block_number' => 70000100,
                    'gas_used' => 337674,
                    'effective_gas_price' => '6000000',
                ];
            }

            public function recordRefund(string $pullId, int $amountIdr, string $ledgerEntryHash, string $reasonHash): array
            {
                $this->state->recordedRefunds[] = $pullId;

                return [
                    'already_recorded' => false,
                    'tx_hash' => '0x'.hash('sha256', 'tx-record-refund-1'),
                    'block_number' => 70000120,
                    'gas_used' => 112000,
                    'effective_gas_price' => '6000000',
                ];
            }

            public function syncDraw(string $pullId, ?int $fromBlock = null): array
            {
                return [
                    'draw_status' => 'FULFILLED',
                    'vrf_request_id' => '9876543210123456789',
                    'config_version' => 1,
                    'config_hash' => '0xf3d365b833a29a26289b98e22723722b4d8c3e65524ff7542d59bf',
                    'random_word_hex' => '0x'.str_pad('63', 64, '0', STR_PAD_LEFT),
                    'prize_id' => '0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d',
                    'fulfillment_tx_hash' => '0x'.hash('sha256', 'tx-fulfill-1'),
                    'fulfillment_block_number' => 70000108,
                ];
            }

            public function cancelPendingDraw(string $pullId, string $reasonHash): array
            {
                return [];
            }

            public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array
            {
                return ['valid' => true, 'recovered_address' => $expectedAddress];
            }
        });

        // 1. First run fails transiently -> stays PENDING with attempt_count=1 and backoff
        $this->artisan('outbox:process-chain')->assertExitCode(1);
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "submit_draw:{$pullId}",
            'status' => 'PENDING',
            'attempt_count' => 1,
        ]);

        // Make outbox immediately ready and retry -> submits requestDraw()
        OutboxMessage::query()->where('deduplication_key', "submit_draw:{$pullId}")->update([
            'available_at' => now()->subSecond(),
        ]);
        $this->artisan('outbox:process-chain')->assertExitCode(0);

        $this->assertCount(1, $fakeState->submittedDraws);
        $this->assertDatabaseHas('chain_transactions', [
            'purpose' => 'REQUEST_DRAW',
            'pull_id' => $pullId,
            'tx_status' => 'CONFIRMED',
            'gas_used' => 337674,
        ]);
        $this->assertDatabaseHas('draw_records', [
            'pull_id' => $pullId,
            'vrf_request_id' => '9876543210123456789',
            'draw_status' => 'PENDING',
        ]);
        $this->assertDatabaseHas('pulls', [
            'pull_id' => $pullId,
            'status' => 'VRF_PENDING',
        ]);

        // 2. Sync fulfilled VRF draw -> DRAW_COMPLETED + DispenseJob + DISPATCH_DISPENSE outbox
        $this->artisan('chain:sync-draws')->assertExitCode(0);
        $this->assertDatabaseHas('draw_records', [
            'pull_id' => $pullId,
            'draw_status' => 'FULFILLED',
        ]);
        $this->assertDatabaseHas('pulls', [
            'pull_id' => $pullId,
            'status' => 'DRAW_COMPLETED',
        ]);
        $job = DispenseJob::query()->where('pull_id', $pullId)->firstOrFail();
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "dispatch_dispense:{$job->dispense_id}",
            'event_type' => 'DISPATCH_DISPENSE',
            'status' => 'PENDING',
        ]);

        // 3. Simulate physical dispense failure -> RECORD_REFUND_ONCHAIN outbox -> outbox:process-chain relays recordRefund()
        app(DispenseService::class)->handleTelemetry('GACHA-001', $job->dispense_id, [
            'status' => 'FAILED',
            'reason_code' => 'NO_DROP_DETECTED',
        ]);

        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "record_refund:{$pullId}",
            'event_type' => 'RECORD_REFUND_ONCHAIN',
            'status' => 'PENDING',
        ]);

        $this->artisan('outbox:process-chain')->assertExitCode(0);
        $this->assertCount(1, $fakeState->recordedRefunds);
        $this->assertDatabaseHas('chain_transactions', [
            'purpose' => 'RECORD_REFUND',
            'pull_id' => $pullId,
            'tx_status' => 'CONFIRMED',
        ]);
        $this->assertDatabaseHas('refunds', [
            'pull_id' => $pullId,
            'status' => 'RECORDED_ONCHAIN',
            'onchain_tx_hash' => '0x'.hash('sha256', 'tx-record-refund-1'),
        ]);
        $this->assertDatabaseHas('pulls', [
            'pull_id' => $pullId,
            'status' => 'REFUNDED',
        ]);
    }

    public function test_sync_draws_auto_cancels_timed_out_vrf_and_queues_refund(): void
    {
        $machine = Machine::query()->where('machine_code', 'GACHA-001')->firstOrFail();
        $user = User::query()->create([
            'public_id' => '44444444-4444-4444-8444-444444444444',
            'name' => 'VRF Timeout Tester',
            'email' => 'vrf-timeout@example.com',
            'password' => 'secret1234',
            'status' => 'ACTIVE',
        ]);
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => 50000,
            'reserved_balance' => 0,
            'version' => 0,
        ]);

        $nonce = '0x'.hash('sha256', 'timeout-nonce-1');
        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'CLAIMED',
            'expires_at' => now()->addMinutes(5),
            'claimed_by_user_id' => $user->id,
        ]);

        $pullId = '0x'.hash('sha256', 'timeout-pull-1');
        app(WalletLedgerService::class)->reserveForPull($wallet->id, 10000, $pullId, "pull_reserve:{$pullId}");

        Pull::query()->create([
            'pull_id' => $pullId,
            'client_request_id' => 'req-timeout-1',
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'machine_id' => $machine->id,
            'machine_session_id' => $session->id,
            'machine_nonce' => $nonce,
            'machine_nonce_hash' => hash('sha256', $nonce),
            'config_version' => 1,
            'price_idr' => 10000,
            'player_address' => '0x70997970c51812dc3a010c7d01b50e0d17dc79c8',
            'status' => 'VRF_PENDING',
            'request_deadline' => now()->addMinutes(10),
        ]);

        DrawRecord::query()->create([
            'pull_id' => $pullId,
            'chain_id' => 84532,
            'contract_address' => '0x9d4b4ccfa2ba944a3291dc2e810ae366a069b281',
            'vrf_request_id' => '112233445566778899',
            'config_version' => 1,
            'config_hash' => '0xf3d365b833a29a26289b98e22723722b4d8c3e65524ff7542d59bf',
            'request_tx_hash' => '0x'.hash('sha256', 'req-timeout-tx'),
            'request_block_number' => 70000200,
            'draw_status' => 'PENDING',
        ]);

        $state = new class {
            public array $cancelled = [];
        };

        $this->app->instance(BlockchainRelayer::class, new class($state) implements BlockchainRelayer {
            public function __construct(private object $state) {}

            public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array
            {
                return [];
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
                return [
                    'draw_status' => 'PENDING',
                    'requested_at' => 1700000000,
                    'min_cancel_delay' => 300,
                    'block_timestamp' => 1700000350, // > requested_at + 300
                ];
            }

            public function cancelPendingDraw(string $pullId, string $reasonHash): array
            {
                $this->state->cancelled[] = ['pullId' => $pullId, 'reasonHash' => $reasonHash];

                return [
                    'already_cancelled' => false,
                    'draw_status' => 3,
                    'tx_hash' => '0x'.hash('sha256', 'tx-cancel-vrf-timeout'),
                    'block_number' => 70000250,
                    'gas_used' => 65000,
                    'effective_gas_price' => '6000000',
                ];
            }

            public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array
            {
                return ['valid' => true];
            }
        });

        $this->artisan('chain:sync-draws')->assertExitCode(0);

        $this->assertCount(1, $state->cancelled);
        $this->assertDatabaseHas('chain_transactions', [
            'purpose' => 'CANCEL_DRAW',
            'pull_id' => $pullId,
            'tx_status' => 'CONFIRMED',
        ]);
        $this->assertDatabaseHas('draw_records', [
            'pull_id' => $pullId,
            'draw_status' => 'CANCELLED',
        ]);
        $this->assertDatabaseHas('refunds', [
            'pull_id' => $pullId,
            'reason_code' => 'VRF_TIMEOUT',
            'status' => 'PENDING_AUDIT',
        ]);
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "record_refund:{$pullId}",
            'event_type' => 'RECORD_REFUND_ONCHAIN',
            'status' => 'PENDING',
        ]);

        $wallet->refresh();
        $this->assertSame(50000, $wallet->available_balance);
        $this->assertSame(0, $wallet->reserved_balance);

        // Stale PROCESSING chain outbox row (> 120s) is reclaimed and processed cleanly
        \Illuminate\Support\Facades\DB::table('outbox_messages')
            ->where('deduplication_key', "record_refund:{$pullId}")
            ->update([
                'status' => 'PROCESSING',
                'updated_at' => now()->subMinutes(5),
            ]);

        $this->artisan('outbox:process-chain')->assertExitCode(0);
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "record_refund:{$pullId}",
            'status' => 'PROCESSED',
        ]);
    }
}
