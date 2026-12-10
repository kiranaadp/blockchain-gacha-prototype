<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispenseJob;
use App\Services\DispenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class OperatorDispenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = strtoupper(trim((string) $request->query('status', 'UNKNOWN')));
        $allowedStatuses = ['ALL', 'PREPARED', 'COMMAND_SENT', 'ACTUATING', 'DISPENSED', 'FAILED', 'UNKNOWN'];
        if (! in_array($status, $allowedStatuses, true)) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Invalid dispense job status filter.',
                ],
            ], 400);
        }

        $query = DispenseJob::query()
            ->with(['machine:id,machine_code,name', 'pull:id,pull_id,user_id,status,price_idr'])
            ->orderByDesc('updated_at');

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        $jobs = $query->limit(50)->get()->map(fn (DispenseJob $job): array => [
            'dispense_id' => $job->dispense_id,
            'pull_id' => $job->pull_id,
            'machine_code' => $job->machine?->machine_code,
            'prize_id' => $job->prize_id,
            'status' => $job->status,
            'sensor_result' => $job->sensor_result,
            'attempt_count' => $job->attempt_count,
            'pull_status' => $job->pull?->status,
            'price_idr' => $job->pull?->price_idr,
            'last_command_at' => $job->last_command_at?->toIso8601String(),
            'updated_at' => $job->updated_at?->toIso8601String(),
        ]);

        return response()->json([
            'data' => $jobs,
        ]);
    }

    public function reconcile(
        Request $request,
        string $dispenseId,
        DispenseService $dispenseService,
    ): JsonResponse {
        $validated = $request->validate([
            'resolution' => ['required', 'string', Rule::in(['DISPENSED', 'FAILED'])],
            'reason_code' => ['nullable', 'string', 'max:40'],
        ]);

        $job = DispenseJob::query()->where('dispense_id', $dispenseId)->first();
        if ($job === null) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Dispense job not found.',
                ],
            ], 404);
        }

        if ($job->status !== 'UNKNOWN') {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_STATE',
                    'message' => "Only dispense jobs in UNKNOWN state can be reconciled (current={$job->status}).",
                ],
            ], 409);
        }

        $resolution = strtoupper((string) $validated['resolution']);
        $reasonCode = trim((string) ($validated['reason_code'] ?? 'OPERATOR_RECONCILED'));
        if ($reasonCode === '') {
            $reasonCode = 'OPERATOR_RECONCILED';
        }

        try {
            $updated = $dispenseService->reconcileUnknown($job, $resolution, $reasonCode);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_STATE',
                    'message' => $e->getMessage(),
                ],
            ], 409);
        }

        $updated->load(['machine:id,machine_code', 'pull:id,pull_id,status']);

        return response()->json([
            'data' => [
                'dispense_id' => $updated->dispense_id,
                'pull_id' => $updated->pull_id,
                'machine_code' => $updated->machine?->machine_code,
                'status' => $updated->status,
                'sensor_result' => $updated->sensor_result,
                'pull_status' => $updated->pull?->status,
            ],
        ]);
    }
}
