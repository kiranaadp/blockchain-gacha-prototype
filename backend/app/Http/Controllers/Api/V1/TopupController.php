<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\PaymentProviderUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Models\Wallet;
use App\Services\MidtransService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TopupController extends Controller
{
    public function __construct(
        private readonly MidtransService $midtrans,
    ) {}

    public function store(Request $request): JsonResponse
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

        $rawAmount = $request->input('amount');
        if (! is_int($rawAmount)) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'amount must be an integer Rupiah value (no decimals).',
                ],
            ], 400);
        }

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1000', 'max:100000000'],
            'payment_method' => ['required', 'string', Rule::in(['qris', 'va'])],
            'bank_code' => [
                Rule::requiredIf($request->input('payment_method') === 'va'),
                'nullable',
                'string',
                Rule::in(['bca', 'bni', 'bri', 'permata', 'cimb']),
            ],
        ]);

        /** @var User $user */
        $user = $request->user();
        $amount = (int) $validated['amount'];
        $method = (string) $validated['payment_method'];
        $bankCode = $method === 'va' ? (string) $validated['bank_code'] : null;

        $existing = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $this->respondForExistingOrder($existing, $amount, $method, $bankCode);
        }

        $orderId = sprintf('GCH-%s-%s', now()->format('Ymd'), strtoupper(Str::random(8)));

        // Reserve the (user_id, idempotency_key) slot in DB BEFORE invoking Midtrans /v2/charge
        // so concurrent requests with the same Idempotency-Key cannot issue duplicate charges.
        try {
            /** @var PaymentOrder $order */
            $order = DB::transaction(function () use (
                $user,
                $orderId,
                $idempotencyKey,
                $method,
                $bankCode,
                $amount,
            ): PaymentOrder {
                $wallet = Wallet::query()->firstOrCreate(
                    ['user_id' => $user->id, 'currency' => 'IDR'],
                    ['available_balance' => 0, 'reserved_balance' => 0, 'version' => 0],
                );

                return PaymentOrder::query()->create([
                    'order_id' => $orderId,
                    'idempotency_key' => $idempotencyKey,
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'provider' => 'MIDTRANS',
                    'payment_method' => $method,
                    'bank_code' => $bankCode,
                    'amount' => $amount,
                    'currency' => 'IDR',
                    'local_status' => 'CREATING',
                ]);
            });
        } catch (QueryException $e) {
            if (! $this->isUniqueConstraintViolation($e)) {
                throw $e;
            }

            $concurrent = PaymentOrder::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($concurrent !== null) {
                return $this->respondForExistingOrder($concurrent, $amount, $method, $bankCode);
            }

            throw $e;
        }

        try {
            $chargeResponse = $this->midtrans->chargeTopup($orderId, $amount, $method, $bankCode);
        } catch (PaymentProviderUnavailableException $e) {
            PaymentOrder::query()
                ->whereKey($order->id)
                ->where('local_status', 'CREATING')
                ->delete();

            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 503);
        }

        $paymentDetails = $this->midtrans->extractPaymentDetails($method, $bankCode, $chargeResponse);
        $expiresAt = isset($paymentDetails['expires_at'])
            ? Carbon::parse((string) $paymentDetails['expires_at'])
            : now()->addMinutes(15);

        $order->update([
            'local_status' => 'PENDING',
            'provider_status' => (string) ($chargeResponse['transaction_status'] ?? 'pending'),
            'provider_transaction_id' => $chargeResponse['transaction_id'] ?? null,
            'payment_details_encrypted' => Crypt::encryptString(
                json_encode($paymentDetails, JSON_THROW_ON_ERROR)
            ),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'data' => $this->serializeOrder($order->fresh()),
        ], 201);
    }

    private function respondForExistingOrder(
        PaymentOrder $existing,
        int $amount,
        string $method,
        ?string $bankCode,
    ): JsonResponse {
        if (
            $existing->amount !== $amount
            || $existing->payment_method !== $method
            || $existing->bank_code !== $bankCode
        ) {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => 'Idempotency-Key was already used with a different top-up payload.',
                ],
            ], 409);
        }

        if ($existing->local_status === 'CREATING') {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_IN_FLIGHT',
                    'message' => 'Top-up request with this Idempotency-Key is currently being processed.',
                ],
            ], 409);
        }

        return response()->json([
            'data' => $this->serializeOrder($existing),
        ], 200);
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (in_array($sqlState, ['23000', '23505'], true)) {
            return true;
        }

        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'unique') || str_contains($msg, 'duplicate');
    }

    public function show(Request $request, string $orderId): JsonResponse
    {
        $order = PaymentOrder::query()->where('order_id', $orderId)->first();
        if ($order === null) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Top-up order not found.',
                ],
            ], 404);
        }

        if ($order->user_id !== $request->user()->id) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'You do not own this top-up order.',
                ],
            ], 403);
        }

        return response()->json([
            'data' => $this->serializeOrder($order),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeOrder(PaymentOrder $order): array
    {
        $details = [];
        if ($order->payment_details_encrypted) {
            $decoded = json_decode(Crypt::decryptString($order->payment_details_encrypted), true);
            if (is_array($decoded)) {
                $details = $decoded;
            }
        }

        return [
            'order_id' => $order->order_id,
            'amount' => $order->amount,
            'currency' => $order->currency,
            'status' => $order->local_status,
            'provider_status' => $order->provider_status,
            'payment_method' => $order->payment_method,
            'bank_code' => $order->bank_code,
            'payment_details' => $details,
            'expires_at' => $order->expires_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
        ];
    }
}
