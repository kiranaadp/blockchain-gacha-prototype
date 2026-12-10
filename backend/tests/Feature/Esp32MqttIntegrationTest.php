<?php

namespace Tests\Feature;

use App\Contracts\MqttPublisher;
use App\Exceptions\DeviceStateUnknownException;
use App\Models\DispenseJob;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Models\OutboxMessage;
use App\Models\Pull;
use App\Models\Refund;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use App\Services\DispenseService;
use App\Services\WalletLedgerService;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Esp32MqttIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SECRET = 'dev-device-secret-gacha-001';

    /** @var list<array{topic: string, payload: array<string, mixed>, qos: int}> */
    private array $publishedMqtt = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PrototypeSeeder::class);

        $this->publishedMqtt = [];
        $test = $this;
        $this->app->instance(MqttPublisher::class, new class($test) implements MqttPublisher {
            public function __construct(private Esp32MqttIntegrationTest $test) {}

            public function publish(string $topic, array $payload, int $qos = 1): void
            {
                $this->test->recordPublishedMqtt($topic, $payload, $qos);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordPublishedMqtt(string $topic, array $payload, int $qos): void
    {
        $this->publishedMqtt[] = [
            'topic' => $topic,
            'payload' => $payload,
            'qos' => $qos,
        ];
    }

    /**
     * @return array{machine: Machine, wallet: Wallet, pull: Pull, job: DispenseJob}
     */
    private function seedReservedPullAndDispenseJob(string $suffix = '1', int $initialBalance = 50000): array
    {
        $machine = Machine::query()->where('machine_code', 'GACHA-001')->firstOrFail();

        $user = User::query()->firstOrCreate(
            ['email' => 'player-iot@example.com'],
            [
                'public_id' => '22222222-2222-4222-8222-222222222222',
                'name' => 'IoT Tester',
                'password' => 'secret1234',
                'status' => 'ACTIVE',
            ],
        );

        $wallet = Wallet::query()->firstOrCreate(
            ['user_id' => $user->id, 'currency' => 'IDR'],
            ['available_balance' => $initialBalance, 'reserved_balance' => 0, 'version' => 0],
        );

        $nonce = '0x'.hash('sha256', "nonce-{$suffix}");
        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'CLAIMED',
            'expires_at' => now()->addMinutes(5),
            'claimed_by_user_id' => $user->id,
        ]);

        $pullId = '0x'.hash('sha256', "pull-{$suffix}");
        $dispenseId = '0x'.hash('sha256', "dispense-{$suffix}");
        $config = GachaConfig::query()->where('config_version', 1)->firstOrFail();

        /** @var WalletLedgerService $ledger */
        $ledger = app(WalletLedgerService::class);
        $ledger->reserveForPull($wallet->id, 10000, $pullId, "pull_reserve:{$pullId}");

        $pull = Pull::query()->create([
            'pull_id' => $pullId,
            'client_request_id' => "req-{$suffix}",
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'machine_id' => $machine->id,
            'machine_session_id' => $session->id,
            'machine_nonce' => $nonce,
            'machine_nonce_hash' => hash('sha256', $nonce),
            'config_version' => $config->config_version,
            'price_idr' => 10000,
            'player_address' => '0x34029b4540fc2b4ad7cd908e2c5dd899e3922fae',
            'status' => 'DRAW_COMPLETED',
            'request_deadline' => now()->addMinutes(10),
        ]);

        $job = DispenseJob::query()->create([
            'pull_id' => $pullId,
            'dispense_id' => $dispenseId,
            'machine_id' => $machine->id,
            'prize_id' => 'PRIZE_RARE',
            'status' => 'PREPARED',
            'attempt_count' => 0,
        ]);

        return compact('machine', 'wallet', 'pull', 'job');
    }

    public function test_authenticated_device_can_create_dynamic_qr_session(): void
    {
        // Reject invalid device secret
        $this->withHeader('X-Device-Auth', 'wrong-secret')
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        // Valid device secret issues unique nonce & QR payload
        $res = $this->withHeader('X-Device-Auth', self::DEVICE_SECRET)
            ->postJson('/api/v1/device/v1/machines/GACHA-001/sessions');

        $res->assertStatus(201)
            ->assertJsonPath('machine_id', 'GACHA-001');

        $nonce = (string) $res->json('nonce');
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', $nonce);
        $this->assertDatabaseHas('machine_sessions', [
            'nonce' => $nonce,
            'nonce_hash' => hash('sha256', $nonce),
            'status' => 'ISSUED',
        ]);
    }

    public function test_qos1_duplicate_dispensed_telemetry_settles_pull_exactly_once(): void
    {
        $ctx = $this->seedReservedPullAndDispenseJob('qos1');

        /** @var DispenseService $dispenseService */
        $dispenseService = app(DispenseService::class);
        $dispenseService->dispatchCommand($ctx['job']);

        $this->assertCount(1, $this->publishedMqtt);
        $this->assertSame('gacha/GACHA-001/cmd/dispense', $this->publishedMqtt[0]['topic']);
        $this->assertSame(1, $this->publishedMqtt[0]['qos']);
        $this->assertSame($ctx['job']->dispense_id, $this->publishedMqtt[0]['payload']['dispense_id']);

        // Device reports ACTUATING
        $dispenseService->handleTelemetry('GACHA-001', $ctx['job']->dispense_id, [
            'status' => 'ACTUATING',
            'sensor_result' => 'ACTUATOR_STARTED',
        ]);

        // Duplicate QoS 1 DISPENSED messages (via MQTT listener + HTTPS fallback)
        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders([
                'X-Device-Code' => 'GACHA-001',
                'X-Device-Auth' => self::DEVICE_SECRET,
            ])->postJson("/api/v1/device/v1/dispense/{$ctx['job']->dispense_id}/status", [
                'status' => 'DISPENSED',
                'sensor_result' => 'ITEM_DETECTED',
            ])->assertOk()->assertJsonPath('data.status', 'DISPENSED');
        }

        $ctx['wallet']->refresh();
        $ctx['pull']->refresh();

        $this->assertSame(40000, $ctx['wallet']->available_balance);
        $this->assertSame(0, $ctx['wallet']->reserved_balance);
        $this->assertSame('COMPLETED', $ctx['pull']->status);
        $this->assertSame(
            1,
            WalletLedger::query()->where('entry_type', WalletLedger::TYPE_PULL_SETTLE)->count(),
        );
    }

    public function test_unknown_state_blocks_re_dispatch_until_reconciled_and_refunded(): void
    {
        $ctx1 = $this->seedReservedPullAndDispenseJob('unknown-1');
        $ctx2 = $this->seedReservedPullAndDispenseJob('unknown-2');

        /** @var DispenseService $dispenseService */
        $dispenseService = app(DispenseService::class);
        $dispenseService->dispatchCommand($ctx1['job']);

        // Power/network loss mid-ACTUATING -> device recovers to UNKNOWN
        $dispenseService->handleTelemetry('GACHA-001', $ctx1['job']->dispense_id, [
            'status' => 'ACTUATING',
        ]);
        $dispenseService->handleTelemetry('GACHA-001', $ctx1['job']->dispense_id, [
            'status' => 'UNKNOWN',
            'sensor_result' => 'BOOT_POWER_LOSS',
        ]);

        $ctx1['job']->refresh();
        $ctx1['pull']->refresh();
        $this->assertSame('UNKNOWN', $ctx1['job']->status);
        $this->assertSame('UNKNOWN', $ctx1['pull']->status);

        // Invariant: Must refuse re-dispatching job #1 or dispatching job #2 while machine has UNKNOWN
        $countBefore = count($this->publishedMqtt);
        $this->expectException(DeviceStateUnknownException::class);
        try {
            $dispenseService->dispatchCommand($ctx2['job']);
        } finally {
            $this->assertCount($countBefore, $this->publishedMqtt);
        }
    }

    public function test_reconcile_unknown_as_failed_refunds_balance_and_queues_onchain_audit(): void
    {
        $ctx1 = $this->seedReservedPullAndDispenseJob('reconcile-1');
        $ctx2 = $this->seedReservedPullAndDispenseJob('reconcile-2');

        /** @var DispenseService $dispenseService */
        $dispenseService = app(DispenseService::class);
        $dispenseService->handleTelemetry('GACHA-001', $ctx1['job']->dispense_id, [
            'status' => 'UNKNOWN',
        ]);

        // Reconcile as FAILED -> refunds 10,000 IDR, creates Refund + OutboxMessage, publishes cmd/reconcile
        $reconciled = $dispenseService->reconcileUnknown($ctx1['job'], 'FAILED', 'ACTUATOR_STALL');
        $this->assertSame('FAILED', $reconciled->status);

        $ctx1['wallet']->refresh();
        // Initial 50,000 - 10,000 (job1) - 10,000 (job2) + 10,000 (refund job1) = 40,000 available, 10,000 reserved
        $this->assertSame(40000, $ctx1['wallet']->available_balance);
        $this->assertSame(10000, $ctx1['wallet']->reserved_balance);

        $this->assertDatabaseHas('refunds', [
            'pull_id' => $ctx1['pull']->pull_id,
            'amount' => 10000,
            'reason_code' => 'ACTUATOR_STALL',
            'status' => 'PENDING_AUDIT',
        ]);
        $this->assertSame(1, Refund::query()->where('pull_id', $ctx1['pull']->pull_id)->count());

        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "record_refund:{$ctx1['pull']->pull_id}",
            'event_type' => 'RECORD_REFUND_ONCHAIN',
            'status' => 'PENDING',
        ]);

        $this->assertSame('gacha/GACHA-001/cmd/reconcile', $this->publishedMqtt[0]['topic']);
        $this->assertSame('FAILED', $this->publishedMqtt[0]['payload']['resolution']);

        // Now job #2 can be dispatched cleanly via outbox worker
        OutboxMessage::query()->create([
            'deduplication_key' => "dispatch:{$ctx2['job']->dispense_id}",
            'aggregate_type' => 'DISPENSE',
            'aggregate_id' => $ctx2['job']->dispense_id,
            'event_type' => 'DISPATCH_DISPENSE',
            'payload' => ['dispense_id' => $ctx2['job']->dispense_id],
            'status' => 'PENDING',
            'available_at' => now(),
        ]);

        $this->artisan('outbox:dispatch-mqtt')->assertExitCode(0);
        $this->assertCount(2, $this->publishedMqtt);
        $this->assertSame('gacha/GACHA-001/cmd/dispense', $this->publishedMqtt[1]['topic']);
        $this->assertDatabaseHas('outbox_messages', [
            'deduplication_key' => "dispatch:{$ctx2['job']->dispense_id}",
            'status' => 'PROCESSED',
        ]);
    }
}
