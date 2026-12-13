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

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));

        $orders = PaymentOrder::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = $orders->getCollection()
            ->map(fn (PaymentOrder $order): array => $this->serializeOrder($order))
            ->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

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
            $resolved = $this->handleExistingOrderOnStore($existing, $amount, $method, $bankCode);
            if ($resolved !== null) {
                return $resolved;
            }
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
                $resolved = $this->handleExistingOrderOnStore($concurrent, $amount, $method, $bankCode);
                if ($resolved !== null) {
                    return $resolved;
                }
            }

            throw $e;
        }

        try {
            $chargeResponse = $this->midtrans->chargeTopup($orderId, $amount, $method, $bankCode);
        } catch (PaymentProviderUnavailableException $e) {
            if (! $e->ambiguousOutcome) {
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

            $reconciled = $this->reconcileUnknownProviderOrder($order, deleteIfNotFound: true);
            if ($reconciled['outcome'] === 'RECOVERED') {
                return response()->json([
                    'data' => $this->serializeOrder($reconciled['order']),
                ], 201);
            }

            if ($reconciled['outcome'] === 'CONFIRMED_NOT_FOUND') {
                return response()->json([
                    'error' => [
                        'code' => 'DEPENDENCY_UNAVAILABLE',
                        'message' => $e->getMessage(),
                    ],
                ], 503);
            }

            // Status probe also failed/ambiguous: keep UNKNOWN_PROVIDER_STATE so order_id is preserved
            // and retries cannot create a duplicate charge at Midtrans.
            $order->update(['local_status' => 'UNKNOWN_PROVIDER_STATE']);

            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => 'Midtrans charge outcome is unknown; order preserved for reconciliation.',
                    'order_id' => $order->order_id,
                    'provider_state_unknown' => true,
                ],
            ], 503);
        }

        $this->hydratePendingOrderFromProviderResponse($order, $chargeResponse);

        return response()->json([
            'data' => $this->serializeOrder($order->fresh()),
        ], 201);
    }

    private function handleExistingOrderOnStore(
        PaymentOrder $existing,
        int $amount,
        string $method,
        ?string $bankCode,
    ): ?JsonResponse {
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

        if ($existing->local_status === 'UNKNOWN_PROVIDER_STATE') {
            $reconciled = $this->reconcileUnknownProviderOrder($existing, deleteIfNotFound: true);
            if ($reconciled['outcome'] === 'RECOVERED') {
                return response()->json([
                    'data' => $this->serializeOrder($reconciled['order']),
                ], 200);
            }
            if ($reconciled['outcome'] === 'CONFIRMED_NOT_FOUND') {
                // Midtrans confirmed the previous ambiguous order was never created; allow fresh attempt.
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => 'Previous charge outcome is still unknown; cannot safely create a duplicate charge.',
                    'order_id' => $existing->order_id,
                    'provider_state_unknown' => true,
                ],
            ], 503);
        }

        return response()->json([
            'data' => $this->serializeOrder($existing),
        ], 200);
    }

    /**
     * @return array{outcome: 'RECOVERED'|'CONFIRMED_NOT_FOUND'|'STILL_UNKNOWN', order: ?PaymentOrder}
     */
    private function reconcileUnknownProviderOrder(PaymentOrder $order, bool $deleteIfNotFound): array
    {
        try {
            $statusResp = $this->midtrans->getTransactionStatus($order->order_id);
        } catch (PaymentProviderUnavailableException) {
            return ['outcome' => 'STILL_UNKNOWN', 'order' => $order];
        }

        $statusCode = (string) ($statusResp['status_code'] ?? '');
        if ($statusCode === '404') {
            if ($deleteIfNotFound) {
                PaymentOrder::query()
                    ->whereKey($order->id)
                    ->whereIn('local_status', ['CREATING', 'UNKNOWN_PROVIDER_STATE'])
                    ->delete();

                return ['outcome' => 'CONFIRMED_NOT_FOUND', 'order' => null];
            }

            $order->update([
                'local_status' => 'FAILED',
                'provider_status' => 'not_found',
            ]);

            return ['outcome' => 'CONFIRMED_NOT_FOUND', 'order' => $order->fresh()];
        }

        if (in_array($statusCode, ['200', '201'], true) && ! empty($statusResp['transaction_status'])) {
            $this->hydratePendingOrderFromProviderResponse($order, $statusResp);

            return ['outcome' => 'RECOVERED', 'order' => $order->fresh()];
        }

        return ['outcome' => 'STILL_UNKNOWN', 'order' => $order];
    }

    /**
     * @param  array<string, mixed>  $providerResp
     */
    private function hydratePendingOrderFromProviderResponse(PaymentOrder $order, array $providerResp): void
    {
        $paymentDetails = $this->midtrans->extractPaymentDetails(
            $order->payment_method,
            $order->bank_code,
            $providerResp,
        );
        $expiresAt = isset($paymentDetails['expires_at'])
            ? Carbon::parse((string) $paymentDetails['expires_at'])
            : now()->addMinutes(15);

        $providerStatus = strtolower((string) ($providerResp['transaction_status'] ?? 'pending'));
        $terminalFailureMap = [
            'expire' => 'EXPIRED',
            'cancel' => 'CANCELLED',
            'deny' => 'FAILED',
            'failure' => 'FAILED',
        ];
        $localStatus = $terminalFailureMap[$providerStatus] ?? 'PENDING';

        $order->update([
            'local_status' => $localStatus,
            'provider_status' => $providerStatus,
            'provider_transaction_id' => $providerResp['transaction_id'] ?? $order->provider_transaction_id,
            'payment_details_encrypted' => Crypt::encryptString(
                json_encode($paymentDetails, JSON_THROW_ON_ERROR)
            ),
            'expires_at' => $expiresAt,
        ]);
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

        if ($order->local_status === 'UNKNOWN_PROVIDER_STATE') {
            $reconciled = $this->reconcileUnknownProviderOrder($order, deleteIfNotFound: false);
            $order = $reconciled['order'] ?? $order;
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
