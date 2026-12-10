<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispenseJob;
use App\Models\Machine;
use App\Models\MachineSession;
use App\Services\DispenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    public function __construct(
        private readonly DispenseService $dispenseService,
    ) {}

    public function createSession(Request $request, string $code): JsonResponse
    {
        /** @var Machine $machine */
        $machine = $request->attributes->get('authenticated_machine');

        if ($machine->machine_code !== $code) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Authenticated device does not match requested machine code.',
                ],
            ], 403);
        }

        $ttlSeconds = max(30, min(600, (int) $request->input('ttl_seconds', 300)));
        $nonce = '0x'.bin2hex(random_bytes(32));
        $nonceHash = hash('sha256', $nonce);
        $expiresAt = now()->addSeconds($ttlSeconds);

        $session = MachineSession::query()->create([
            'machine_id' => $machine->id,
            'nonce' => $nonce,
            'nonce_hash' => $nonceHash,
            'status' => 'ISSUED',
            'expires_at' => $expiresAt,
        ]);

        $qrPayload = json_encode([
            'v' => 1,
            'machine_id' => $machine->machine_code,
            'nonce' => $session->nonce,
            'expires_at' => $expiresAt->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        return response()->json([
            'machine_id' => $machine->machine_code,
            'nonce' => $session->nonce,
            'expires_at' => $expiresAt->toIso8601String(),
            'qr_payload' => $qrPayload,
        ], 201);
    }

    public function reportDispenseStatus(Request $request, string $dispenseId): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['ACTUATING', 'DISPENSED', 'UNKNOWN', 'FAILED'])],
            'sensor_result' => ['sometimes', 'nullable', 'string', 'max:24'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'details' => ['sometimes', 'array'],
        ]);

        /** @var Machine $machine */
        $machine = $request->attributes->get('authenticated_machine');
        $job = DispenseJob::query()->where('dispense_id', $dispenseId)->first();

        if ($job === null) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Dispense job not found.',
                ],
            ], 404);
        }

        if ($job->machine_id !== $machine->id) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Dispense job belongs to another machine.',
                ],
            ], 403);
        }

        $updated = $this->dispenseService->handleTelemetry(
            machineCode: $machine->machine_code,
            dispenseId: $dispenseId,
            payload: $validated,
        );

        return response()->json([
            'data' => [
                'dispense_id' => $updated->dispense_id,
                'pull_id' => $updated->pull_id,
                'status' => $updated->status,
                'sensor_result' => $updated->sensor_result,
                'device_confirmed_at' => $updated->device_confirmed_at?->toIso8601String(),
            ],
        ]);
    }
}
