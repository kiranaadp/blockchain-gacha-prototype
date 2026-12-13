<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\BlockchainRelayer;
use App\Exceptions\BlockchainRelayerException;
use App\Exceptions\InsufficientBalanceException;
use App\Http\Controllers\Controller;
use App\Models\GachaConfig;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Models\OutboxMessage;
use App\Models\Pull;
use App\Models\User;
use App\Models\UserSigner;
use App\Models\Wallet;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PullController extends Controller
{
    public function __construct(
        private readonly WalletLedgerService $walletLedger,
        private readonly BlockchainRelayer $relayer,
    ) {}

    public function prepare(Request $request): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Idempotency-Key header is required (1-100 chars).',
                ],
            ], 400);
        }

        $validated = $request->validate([
            'machine_id' => ['required', 'string', 'max:64'],
            'machine_nonce' => ['required', 'string', 'regex:/^0x[0-9a-fA-F]{64}$/'],
            'config_version' => ['required', 'integer', 'min:1'],
            'player_address' => ['sometimes', 'string', 'regex:/^0x[0-9a-fA-F]{40}$/'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $chainId = (int) config('services.blockchain.chain_id', 84532);
        $contractAddress = (string) config('services.blockchain.contract_address', '');

        $playerAddress = isset($validated['player_address'])
            ? strtolower($validated['player_address'])
            : UserSigner::query()
                ->where('user_id', $user->id)
                ->where('chain_id', $chainId)
                ->orderByDesc('is_primary')
                ->value('signer_address');

        if (! $playerAddress) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'No linked EVM signer address found for this user.',
                ],
            ], 400);
        }

        $existing = Pull::query()
            ->where('user_id', $user->id)
            ->where('client_request_id', $idempotencyKey)
            ->first();

        $machine = Machine::query()->where('machine_code', $validated['machine_id'])->first();
        if (! $machine) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Machine not found.',
                ],
            ], 404);
        }

        if ($existing !== null) {
            if (
                $existing->machine_id !== $machine->id
                || strtolower($existing->machine_nonce) !== strtolower($validated['machine_nonce'])
                || $existing->config_version !== (int) $validated['config_version']
            ) {
                return response()->json([
                    'error' => [
                        'code' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'Idempotency-Key already used with different pull parameters.',
                    ],
                ], 409);
            }

            return response()->json([
                'data' => $this->buildPrepareResponse($existing, $machine->machine_code, $chainId, $contractAddress),
            ], 200);
        }

        if ($machine->status !== 'ACTIVE') {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Machine is not active.',
                ],
            ], 403);
        }

        $activeConfig = GachaConfig::query()
            ->where('local_status', 'ACTIVE')
            ->orderByDesc('config_version')
            ->first();

        if (! $activeConfig || $activeConfig->config_version !== (int) $validated['config_version']) {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => 'Requested config_version does not match active configuration.',
                ],
            ], 409);
        }

        $priceIdr = (int) ($activeConfig->manifest_json['price_idr'] ?? 10000);
        $nonce = strtolower($validated['machine_nonce']);
        $nonceHash = hash('sha256', $nonce);
        $pullId = '0x'.bin2hex(random_bytes(32));

        $outcome = DB::transaction(function () use (
            $user,
            $machine,
            $activeConfig,
            $priceIdr,
            $nonce,
            $nonceHash,
            $pullId,
            $idempotencyKey,
            $playerAddress,
        ): array {
            $session = MachineSession::query()
                ->where('machine_id', $machine->id)
                ->where('nonce_hash', $nonceHash)
                ->lockForUpdate()
                ->first();

            if (! $session || $session->status !== 'ISSUED' || $session->expires_at->isPast()) {
                return ['error' => 'NONCE_USED_OR_EXPIRED'];
            }

            $wallet = Wallet::query()->firstOrCreate(
                ['user_id' => $user->id, 'currency' => 'IDR'],
                ['available_balance' => 0, 'reserved_balance' => 0, 'version' => 0],
            );

            $deadline = now()->addMinutes(10);

            $pull = Pull::query()->create([
                'pull_id' => $pullId,
                'client_request_id' => $idempotencyKey,
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'machine_id' => $machine->id,
                'machine_session_id' => $session->id,
                'machine_nonce' => $nonce,
                'machine_nonce_hash' => $nonceHash,
                'config_version' => $activeConfig->config_version,
                'price_idr' => $priceIdr,
                'player_address' => $playerAddress,
                'status' => 'PREPARED',
                'request_deadline' => $deadline,
            ]);

            $session->forceFill([
                'status' => 'CLAIMED',
                'claimed_by_user_id' => $user->id,
                'claimed_pull_id' => $pullId,
                'used_at' => now(),
            ])->save();

            return ['pull' => $pull];
        });

        if (isset($outcome['error'])) {
            return response()->json([
                'error' => [
                    'code' => 'NONCE_USED_OR_EXPIRED',
                    'message' => 'Machine QR nonce is already used or expired.',
                ],
            ], 409);
        }

        /** @var Pull $pull */
        $pull = $outcome['pull'];

        return response()->json([
            'data' => $this->buildPrepareResponse($pull, $machine->machine_code, $chainId, $contractAddress),
        ], 201);
    }

    public function confirm(Request $request, string $pullId): JsonResponse
    {
        $validated = $request->validate([
            'player_signature' => ['required', 'string', 'regex:/^0x[0-9a-fA-F]{130}$/'],
        ]);

        $pull = Pull::query()->with('machine')->where('pull_id', $pullId)->first();
        if (! $pull) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Pull not found.',
                ],
            ], 404);
        }

        if ($pull->user_id !== $request->user()->id) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'You do not own this pull.',
                ],
            ], 403);
        }

        if ($pull->status !== 'PREPARED') {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => "Pull is already in status {$pull->status}.",
                ],
            ], 409);
        }

        if ($pull->request_deadline->isPast()) {
            return response()->json([
                'error' => [
                    'code' => 'NONCE_USED_OR_EXPIRED',
                    'message' => 'Pull authorization deadline expired.',
                ],
            ], 409);
        }

        $auth = [
            'pullId' => $pull->pull_id,
            'player' => $pull->player_address,
            'machineId' => $pull->machine->machine_code,
            'machineNonce' => $pull->machine_nonce,
            'configVersion' => $pull->config_version,
            'priceIdr' => $pull->price_idr,
            'deadline' => $pull->request_deadline->getTimestamp(),
        ];

        try {
            $signResult = $this->relayer->signAuthorization(
                auth: $auth,
                playerSignature: $validated['player_signature'],
                signAsBackend: true,
            );
        } catch (BlockchainRelayerException $e) {
            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 503);
        }

        if (($signResult['player_signature_valid'] ?? false) !== true) {
            return response()->json([
                'error' => [
                    'code' => 'SIGNATURE_INVALID',
                    'message' => 'EIP-712 player signature is invalid.',
                ],
            ], 422);
        }

        $backendSignature = (string) ($signResult['backend_signature'] ?? '');
        $typedDataHash = (string) ($signResult['typed_data_hash'] ?? '');
        if (
            preg_match('/^0x[0-9a-fA-F]{130}$/', $backendSignature) !== 1
            || preg_match('/^0x[0-9a-fA-F]{64}$/', $typedDataHash) !== 1
        ) {
            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => 'Backend signer failed to produce a valid EIP-712 attestation.',
                ],
            ], 503);
        }

        try {
            $updated = DB::transaction(function () use ($pull, $validated, $backendSignature, $typedDataHash): array {
                /** @var Pull $lockedPull */
                $lockedPull = Pull::query()
                    ->whereKey($pull->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedPull->status !== 'PREPARED') {
                    return ['status_conflict' => $lockedPull->status, 'pull' => $lockedPull];
                }

                if ($lockedPull->request_deadline->isPast()) {
                    return ['expired' => true];
                }

                $this->walletLedger->reserveForPull(
                    walletId: $lockedPull->wallet_id,
                    amountIdr: $lockedPull->price_idr,
                    pullId: $lockedPull->pull_id,
                    idempotencyKey: "pull_reserve:{$lockedPull->pull_id}",
                );

                $lockedPull->forceFill([
                    'player_signature' => $validated['player_signature'],
                    'backend_signature' => $backendSignature,
                    'typed_data_hash' => $typedDataHash,
                    'status' => 'RESERVED',
                    'reserved_at' => now(),
                ])->save();

                OutboxMessage::query()->firstOrCreate(
                    ['deduplication_key' => "submit_draw:{$lockedPull->pull_id}"],
                    [
                        'aggregate_type' => 'PULL',
                        'aggregate_id' => $lockedPull->pull_id,
                        'event_type' => 'SUBMIT_DRAW_ONCHAIN',
                        'payload' => [
                            'pull_id' => $lockedPull->pull_id,
                            'config_version' => $lockedPull->config_version,
                            'price_idr' => $lockedPull->price_idr,
                        ],
                        'status' => 'PENDING',
                        'available_at' => now(),
                    ],
                );

                return ['pull' => $lockedPull];
            });
        } catch (InsufficientBalanceException $e) {
            return response()->json([
                'error' => [
                    'code' => 'INSUFFICIENT_BALANCE',
                    'message' => $e->getMessage(),
                ],
            ], 409);
        }

        if (isset($updated['expired'])) {
            return response()->json([
                'error' => [
                    'code' => 'NONCE_USED_OR_EXPIRED',
                    'message' => 'Pull authorization deadline expired.',
                ],
            ], 409);
        }

        if (isset($updated['status_conflict'])) {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => "Pull is already in status {$updated['status_conflict']}.",
                ],
            ], 409);
        }

        /** @var Pull $confirmedPull */
        $confirmedPull = $updated['pull'];

        return response()->json([
            'data' => [
                'pull_id' => $confirmedPull->pull_id,
                'status' => $confirmedPull->status,
                'price_idr' => $confirmedPull->price_idr,
                'typed_data_hash' => $confirmedPull->typed_data_hash,
                'reserved_at' => $confirmedPull->reserved_at?->toIso8601String(),
            ],
        ], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));

        $pulls = Pull::query()
            ->with(['machine:id,machine_code,name', 'drawRecord', 'dispenseJob', 'refund'])
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = $pulls->getCollection()->map(fn (Pull $pull): array => [
            'pull_id' => $pull->pull_id,
            'status' => $pull->status,
            'config_version' => $pull->config_version,
            'price_idr' => $pull->price_idr,
            'machine_code' => $pull->machine?->machine_code,
            'machine_name' => $pull->machine?->name,
            'draw_status' => $pull->drawRecord?->draw_status,
            'prize_id' => $pull->drawRecord?->prize_id,
            'dispense_status' => $pull->dispenseJob?->status ?? 'NOT_STARTED',
            'refund_status' => $pull->refund?->status,
            'created_at' => $pull->created_at?->toIso8601String(),
        ])->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $pulls->currentPage(),
                'last_page' => $pulls->lastPage(),
                'per_page' => $pulls->perPage(),
                'total' => $pulls->total(),
            ],
        ]);
    }

    public function show(Request $request, string $pullId): JsonResponse
    {
        $pull = Pull::query()
            ->with(['drawRecord', 'dispenseJob', 'refund'])
            ->where('pull_id', $pullId)
            ->first();

        if (! $pull) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Pull not found.',
                ],
            ], 404);
        }

        if ($pull->user_id !== $request->user()->id) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'You do not own this pull.',
                ],
            ], 403);
        }

        return response()->json([
            'data' => [
                'pull_id' => $pull->pull_id,
                'status' => $pull->status,
                'config_version' => $pull->config_version,
                'price_idr' => $pull->price_idr,
                'draw' => $pull->drawRecord,
                'dispense' => $pull->dispenseJob,
                'refund' => $pull->refund,
            ],
        ]);
    }

    public function audit(string $pullId): JsonResponse
    {
        $pull = Pull::query()
            ->with(['machine:id,machine_code,name', 'drawRecord', 'refund'])
            ->where('pull_id', $pullId)
            ->first();

        if (! $pull) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Pull not found.',
                ],
            ], 404);
        }

        $config = GachaConfig::query()
            ->where('config_version', $pull->config_version)
            ->first();

        return response()->json([
            'data' => [
                'pull_id' => $pull->pull_id,
                'pull_status' => $pull->status,
                'machine_code' => $pull->machine?->machine_code,
                'config_version' => $pull->config_version,
                'config_hash' => $config?->config_hash,
                'manifest_hash' => $config?->manifest_hash,
                'draw_record' => $pull->drawRecord,
                'refund' => $pull->refund,
                'created_at' => $pull->created_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPrepareResponse(
        Pull $pull,
        string $machineCode,
        int $chainId,
        string $contractAddress,
    ): array {
        $deadline = $pull->request_deadline->getTimestamp();
        $auth = [
            'pullId' => $pull->pull_id,
            'player' => $pull->player_address,
            'machineId' => $machineCode,
            'machineNonce' => $pull->machine_nonce,
            'configVersion' => $pull->config_version,
            'priceIdr' => $pull->price_idr,
            'deadline' => $deadline,
        ];

        $machineIdBytes32 = $machineCode;
        if ($contractAddress !== '') {
            try {
                $signPreview = $this->relayer->signAuthorization($auth, null, false);
                $machineIdBytes32 = (string) ($signPreview['machine_id_bytes32'] ?? $machineCode);
            } catch (BlockchainRelayerException) {
                // Fallback if node bridge is unavailable during prepare
            }
        }

        return [
            'pull_id' => $pull->pull_id,
            'price_idr' => $pull->price_idr,
            'config_version' => $pull->config_version,
            'deadline' => $deadline,
            'typed_data' => [
                'domain' => [
                    'name' => 'GachaAuditDraw',
                    'version' => '1',
                    'chainId' => $chainId,
                    'verifyingContract' => $contractAddress,
                ],
                'types' => [
                    'PullAuthorization' => [
                        ['name' => 'pullId', 'type' => 'bytes32'],
                        ['name' => 'player', 'type' => 'address'],
                        ['name' => 'machineId', 'type' => 'bytes32'],
                        ['name' => 'machineNonce', 'type' => 'bytes32'],
                        ['name' => 'configVersion', 'type' => 'uint64'],
                        ['name' => 'priceIdr', 'type' => 'uint256'],
                        ['name' => 'deadline', 'type' => 'uint64'],
                    ],
                ],
                'primaryType' => 'PullAuthorization',
                'message' => [
                    'pullId' => $pull->pull_id,
                    'player' => $pull->player_address,
                    'machineId' => $machineIdBytes32,
                    'machineNonce' => $pull->machine_nonce,
                    'configVersion' => $pull->config_version,
                    'priceIdr' => $pull->price_idr,
                    'deadline' => $deadline,
                ],
            ],
        ];
    }
}
