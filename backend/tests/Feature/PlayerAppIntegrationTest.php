<?php

namespace Tests\Feature;

use App\Contracts\BlockchainRelayer;
use App\Models\DrawRecord;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Models\PaymentOrder;
use App\Models\Pull;
use App\Models\Refund;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlayerAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);

        Config::set('services.blockchain.chain_id', 84532);
        Config::set('services.blockchain.contract_address', '0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281');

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

    private function createPlayerWithWallet(string $name, string $email, int $balance = 0): array
    {
        $user = User::query()->create([
            'public_id' => (string) Str::uuid(),
            'name' => $name,
            'email' => $email,
            'password' => 'Password123!',
        ]);

        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => 'IDR',
            'available_balance' => $balance,
            'reserved_balance' => 0,
            'version' => 0,
        ]);

        return [$user, $wallet];
    }

    private function createPullRecord(User $user, Wallet $wallet, Machine $machine, string $pullId, string $status, string $nonce): Pull
    {
        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'CLAIMED',
            'expires_at' => now()->addMinutes(5),
            'claimed_by_user_id' => $user->id,
            'claimed_pull_id' => $pullId,
            'used_at' => now(),
        ]);

        return Pull::query()->create([
            'pull_id' => $pullId,
            'client_request_id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'machine_id' => $machine->id,
            'machine_session_id' => $session->id,
            'machine_nonce' => $nonce,
            'machine_nonce_hash' => hash('sha256', $nonce),
            'config_version' => 1,
            'price_idr' => 10000,
            'player_address' => '0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE',
            'status' => $status,
            'request_deadline' => now()->addMinutes(10),
        ]);
    }

    public function test_public_pages_render_without_authentication(): void
    {
        $this->get('/')->assertOk();
        $this->get('/onboarding')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
        $this->get('/verify')->assertOk()->assertSee('Verify Your Draw');
    }

    public function test_protected_player_pages_redirect_guests_to_login(): void
    {
        foreach (['/dashboard', '/wallet', '/scan', '/pull/confirmation', '/history', '/profile'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_web_register_dashboard_and_logout_flow(): void
    {
        $this->post('/register', [
            'name' => 'Kirana Player',
            'email' => 'kirana@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect('/dashboard');

        $user = User::query()->where('email', 'kirana@example.com')->firstOrFail();
        Wallet::query()->where('user_id', $user->id)->update(['available_balance' => 35000]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Kirana Player')
            ->assertSee('35.000');

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_pull_and_topup_history_apis_are_authenticated_and_isolated(): void
    {
        [$owner, $ownerWallet] = $this->createPlayerWithWallet('Owner Player', 'owner-hist@example.com', 50000);
        [$other, $otherWallet] = $this->createPlayerWithWallet('Other Player', 'other-hist@example.com', 50000);
        $machine = Machine::query()->firstOrFail();

        $ownerPullId = '0x'.str_repeat('11', 32);
        $otherPullId = '0x'.str_repeat('22', 32);

        $this->createPullRecord($owner, $ownerWallet, $machine, $ownerPullId, 'PREPARED', 'nonce-owner-001');
        $this->createPullRecord($other, $otherWallet, $machine, $otherPullId, 'PREPARED', 'nonce-other-001');

        PaymentOrder::query()->create([
            'order_id' => 'GCH-OWN-001',
            'idempotency_key' => 'idem-topup-owner-001',
            'user_id' => $owner->id,
            'wallet_id' => $ownerWallet->id,
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'amount' => 50000,
            'currency' => 'IDR',
            'local_status' => 'PENDING',
        ]);

        PaymentOrder::query()->create([
            'order_id' => 'GCH-OTH-001',
            'idempotency_key' => 'idem-topup-other-001',
            'user_id' => $other->id,
            'wallet_id' => $otherWallet->id,
            'provider' => 'midtrans',
            'payment_method' => 'qris',
            'amount' => 25000,
            'currency' => 'IDR',
            'local_status' => 'PENDING',
        ]);

        $this->getJson('/api/v1/pulls')->assertUnauthorized();
        $this->getJson('/api/v1/topups')->assertUnauthorized();

        $pullsRes = $this->actingAs($owner)->getJson('/api/v1/pulls')->assertOk();
        $this->assertCount(1, $pullsRes->json('data'));
        $this->assertSame($ownerPullId, $pullsRes->json('data.0.pull_id'));

        $topupsRes = $this->actingAs($owner)->getJson('/api/v1/topups')->assertOk();
        $this->assertCount(1, $topupsRes->json('data'));
        $this->assertSame('GCH-OWN-001', $topupsRes->json('data.0.order_id'));
    }

    public function test_receipt_and_result_enforce_ownership_and_preserve_full_pull_id(): void
    {
        [$owner, $ownerWallet] = $this->createPlayerWithWallet('Owner Receipt', 'owner-receipt@example.com', 50000);
        [$other] = $this->createPlayerWithWallet('Other Receipt', 'other-receipt@example.com', 0);
        $machine = Machine::query()->firstOrFail();
        $config = GachaConfig::query()->where('config_version', 1)->firstOrFail();
        $pullId = '0x'.str_repeat('ab', 32);

        $pull = $this->createPullRecord($owner, $ownerWallet, $machine, $pullId, 'FULFILLED', 'nonce-receipt-001');

        DrawRecord::query()->create([
            'pull_id' => $pull->pull_id,
            'chain_id' => 84532,
            'contract_address' => '0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281',
            'config_version' => 1,
            'config_hash' => $config->config_hash,
            'draw_status' => 'FULFILLED',
            'prize_id' => 'PRIZE_SSR',
            'request_tx_hash' => '0x'.str_repeat('aa', 32),
            'fulfillment_tx_hash' => '0x'.str_repeat('bb', 32),
        ]);

        // Owner sees full 66-char pull ID in receipt
        $this->actingAs($owner)
            ->get("/pulls/{$pullId}/receipt")
            ->assertOk()
            ->assertSee($pullId);

        // Result shows FULFILLED draw and NOT_STARTED dispense (never infers DISPENSED from FULFILLED)
        $resultRes = $this->actingAs($owner)
            ->get("/pulls/{$pullId}/result")
            ->assertOk()
            ->assertSee('FULFILLED')
            ->assertSee('NOT_STARTED');
        $this->assertMatchesRegularExpression('/id="result-dispense-badge"[^>]*>.*?NOT_STARTED.*?<\/span>\s*<\/span>/s', $resultRes->getContent());

        // Other player is blocked from receipt and result
        $this->actingAs($other)
            ->get("/pulls/{$pullId}/receipt")
            ->assertOk()
            ->assertSee('Akses Ditolak');

        $this->actingAs($other)
            ->get("/pulls/{$pullId}/result")
            ->assertOk()
            ->assertSee('Akses Ditolak');
    }

    public function test_public_audit_distinguishes_pending_fulfilled_invalid_not_found_and_refunded(): void
    {
        [$owner, $ownerWallet] = $this->createPlayerWithWallet('Owner Audit', 'owner-audit@example.com', 50000);
        $machine = Machine::query()->firstOrFail();
        $config = GachaConfig::query()->where('config_version', 1)->firstOrFail();

        $pendingPullId = '0x'.str_repeat('33', 32);
        $this->createPullRecord($owner, $ownerWallet, $machine, $pendingPullId, 'RESERVED', 'nonce-audit-pending');

        // Valid pull without draw record yet is FOUND (PENDING), NOT "NOT_FOUND"
        $this->get('/verify?pullId='.$pendingPullId)
            ->assertOk()
            ->assertSee('data-initial-state="FOUND"', false)
            ->assertSee('Menunggu On-Chain')
            ->assertSee($pendingPullId);

        // Invalid format
        $this->get('/verify?pullId=not-a-valid-pull-id')
            ->assertOk()
            ->assertSee('data-initial-state="INVALID"', false)
            ->assertSee('Format Pull ID Tidak Valid');

        // Unknown valid-format pull ID
        $unknownPullId = '0x'.str_repeat('99', 32);
        $this->get('/verify?pullId='.$unknownPullId)
            ->assertOk()
            ->assertSee('data-initial-state="NOT_FOUND"', false)
            ->assertSee('Pull ID Tidak Ditemukan');

        $this->getJson("/api/v1/pulls/{$unknownPullId}/audit")->assertNotFound();

        // Fulfilled pull with refund
        $fulfilledPullId = '0x'.str_repeat('44', 32);
        $this->createPullRecord($owner, $ownerWallet, $machine, $fulfilledPullId, 'FULFILLED', 'nonce-audit-fulfilled');

        DrawRecord::query()->create([
            'pull_id' => $fulfilledPullId,
            'chain_id' => 84532,
            'contract_address' => '0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281',
            'config_version' => 1,
            'config_hash' => $config->config_hash,
            'draw_status' => 'FULFILLED',
            'prize_id' => 'PRIZE_RARE',
            'request_tx_hash' => '0x'.str_repeat('cc', 32),
            'fulfillment_tx_hash' => '0x'.str_repeat('dd', 32),
        ]);

        $ledger = WalletLedger::query()->create([
            'wallet_id' => $ownerWallet->id,
            'idempotency_key' => 'idem-refund-ledger-001',
            'entry_type' => WalletLedger::TYPE_PULL_REFUND,
            'reference_type' => 'PULL',
            'reference_id' => $fulfilledPullId,
            'amount' => 10000,
            'available_delta' => 10000,
            'reserved_delta' => 0,
            'created_at' => now(),
        ]);

        Refund::query()->create([
            'pull_id' => $fulfilledPullId,
            'wallet_ledger_id' => $ledger->id,
            'amount' => 10000,
            'reason_code' => 'DISPENSE_FAILED_REFUND',
            'reason_hash' => '0x'.hash('sha256', 'DISPENSE_FAILED_REFUND'),
            'ledger_entry_hash' => '0x'.hash('sha256', 'ledger-001'),
            'status' => 'REFUNDED',
        ]);

        $this->get('/verify?pullId='.$fulfilledPullId)
            ->assertOk()
            ->assertSee('Catatan Undian Ditemukan')
            ->assertSee('PRIZE_RARE')
            ->assertSee('DISPENSE_FAILED_REFUND')
            ->assertSee('https://sepolia.basescan.org/tx/0x'.str_repeat('dd', 32));
    }

    public function test_login_handles_remember_input_safely_and_rejects_duplicate_registration(): void
    {
        [$user] = $this->createPlayerWithWallet('Login QA', 'login-qa@example.com', 10000);

        // Duplicate registration must fail validation
        $this->post('/register', [
            'name' => 'Dup QA',
            'email' => 'login-qa@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertSessionHasErrors('email');

        // Wrong password must fail
        $this->post('/login', [
            'email' => 'login-qa@example.com',
            'password' => 'WrongPassword!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Even if remember=1 is sent, login must succeed without remember_token SQL crash
        $this->post('/login', [
            'email' => 'login-qa@example.com',
            'password' => 'Password123!',
            'remember' => '1',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_all_authenticated_player_pages_render_and_pull_id_is_consistent_end_to_end(): void
    {
        [$user, $wallet] = $this->createPlayerWithWallet('E2E Player', 'e2e@example.com', 50000);
        $machine = Machine::query()->firstOrFail();

        foreach (['/dashboard', '/wallet', '/scan', '/history', '/profile'] as $path) {
            $this->actingAs($user)->get($path)->assertOk();
        }

        // Pull confirmation must render actual prize IDs from GachaConfig (not fallback "PRIZE")
        $this->actingAs($user)
            ->get('/pull/confirmation?machine_id='.$machine->machine_code.'&machine_nonce=nonce-e2e-001&config_version=1')
            ->assertOk()
            ->assertSee('PRIZE_SSR')
            ->assertSee('PRIZE_RARE')
            ->assertSee('PRIZE_COMMON');

        // Link signer + create device session + prepare pull -> backend generates 66-char pull_id
        $signerAddress = '0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE';
        $challenge = $this->actingAs($user)
            ->getJson('/api/v1/me/signers/challenge?chain_id=84532&signer_address='.$signerAddress)
            ->assertOk()
            ->json('data.message');

        $this->actingAs($user)
            ->postJson('/api/v1/me/signers', [
                'chain_id' => 84532,
                'signer_address' => $signerAddress,
                'message' => $challenge,
                'signature' => '0x'.str_repeat('ab', 64).'1b',
            ])
            ->assertStatus(201);

        $nonce = (string) $this->withHeader('X-Device-Auth', 'dev-device-secret-gacha-001')
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(201)
            ->json('nonce');

        $prep = $this->actingAs($user)
            ->withHeader('Idempotency-Key', 'e2e-pull-key-001')
            ->postJson('/api/v1/pulls/prepare', [
                'machine_id' => 'GACHA-001',
                'machine_nonce' => $nonce,
                'config_version' => 1,
            ])
            ->assertStatus(201);

        $pullId = (string) $prep->json('data.pull_id');
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', $pullId);

        // Same Pull ID appears in receipt, result, history, and public verify audit
        $this->actingAs($user)->get("/pulls/{$pullId}/receipt")->assertOk()->assertSee($pullId);
        $this->actingAs($user)->get("/pulls/{$pullId}/result")->assertOk()->assertSee($pullId);
        $this->actingAs($user)->get('/history')->assertOk()->assertSee($pullId);
        $this->get('/verify?pullId='.$pullId)
            ->assertOk()
            ->assertSee('data-initial-state="FOUND"', false)
            ->assertSee($pullId);
    }
}
