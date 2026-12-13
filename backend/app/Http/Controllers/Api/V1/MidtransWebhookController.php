<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\PaymentProviderUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Models\PaymentWebhookEvent;
use App\Services\MidtransService;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MidtransWebhookController extends Controller
{
    public function __construct(
        private readonly MidtransService $midtrans,
        private readonly WalletLedgerService $walletLedger,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');
        $transactionStatus = (string) ($payload['transaction_status'] ?? '');
        $transactionId = (string) ($payload['transaction_id'] ?? '');

        if ($orderId === '' || $statusCode === '' || $grossAmount === '') {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Missing required Midtrans notification fields.',
                ],
            ], 400);
        }

        $fingerprint = hash('sha256', implode('|', [
            $orderId,
            $transactionId,
            $transactionStatus,
            $statusCode,
            $grossAmount,
            $signatureKey,
        ]));

        $event = PaymentWebhookEvent::query()->firstOrCreate(
            ['event_fingerprint' => $fingerprint],
            [
                'provider' => 'MIDTRANS',
                'order_id' => $orderId,
                'provider_transaction_id' => $transactionId !== '' ? $transactionId : null,
                'transaction_status' => $transactionStatus !== '' ? $transactionStatus : null,
                'signature_valid' => false,
                'status_api_verified' => false,
                'processing_status' => 'RECEIVED',
                'sanitized_payload' => $this->midtrans->sanitizeWebhookPayload($payload),
                'received_at' => now(),
            ],
        );

        $signatureValid = $this->midtrans->verifyWebhookSignature(
            $orderId,
            $statusCode,
            $grossAmount,
            $signatureKey,
        );

        if (! $signatureValid) {
            $event->forceFill([
                'signature_valid' => false,
                'processing_status' => 'REJECTED_INVALID_SIGNATURE',
                'processed_at' => now(),
            ])->save();

            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Invalid Midtrans webhook signature.',
                ],
            ], 403);
        }

        $order = PaymentOrder::query()->where('order_id', $orderId)->first();
        if ($order === null) {
            $event->forceFill([
                'signature_valid' => true,
                'processing_status' => 'ORDER_NOT_FOUND',
                'processed_at' => now(),
            ])->save();

            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Payment order not found.',
                ],
            ], 404);
        }

        try {
            $providerStatusResp = $this->midtrans->getTransactionStatus($orderId);
        } catch (PaymentProviderUnavailableException $e) {
            $event->forceFill([
                'signature_valid' => true,
                'processing_status' => 'DEPENDENCY_UNAVAILABLE',
            ])->save();

            return response()->json([
                'error' => [
                    'code' => 'DEPENDENCY_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 503);
        }

        $verifiedOrderId = (string) ($providerStatusResp['order_id'] ?? '');
        $verifiedGross = (string) ($providerStatusResp['gross_amount'] ?? '0');
        $verifiedStatus = strtolower((string) ($providerStatusResp['transaction_status'] ?? ''));
        $fraudStatus = isset($providerStatusResp['fraud_status'])
            ? strtolower((string) $providerStatusResp['fraud_status'])
            : null;
        $verifiedTxId = isset($providerStatusResp['transaction_id'])
            ? (string) $providerStatusResp['transaction_id']
            : $order->provider_transaction_id;

        $verifiedCurrency = strtoupper((string) ($providerStatusResp['currency'] ?? $payload['currency'] ?? $order->currency));

        if (
            $verifiedOrderId !== $orderId
            || abs((float) $verifiedGross - (float) $order->amount) >= 0.0001
            || $verifiedCurrency !== strtoupper((string) $order->currency)
        ) {
            $event->forceFill([
                'signature_valid' => true,
                'status_api_verified' => false,
                'processing_status' => 'STATUS_MISMATCH',
                'processed_at' => now(),
            ])->save();

            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => 'Midtrans Status API mismatch against local order.',
                ],
            ], 409);
        }

        $isSettled = $verifiedStatus === 'settlement'
            || ($verifiedStatus === 'capture' && ($fraudStatus === null || $fraudStatus === 'accept'));

        $terminalFailureMap = [
            'expire' => 'EXPIRED',
            'cancel' => 'CANCELLED',
            'deny' => 'FAILED',
            'failure' => 'FAILED',
        ];

        $result = DB::transaction(function () use (
            $order,
            $verifiedStatus,
            $verifiedTxId,
            $isSettled,
            $terminalFailureMap,
        ): array {
            /** @var PaymentOrder $lockedOrder */
            $lockedOrder = PaymentOrder::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOrder->provider_status = $verifiedStatus;
            $lockedOrder->provider_transaction_id = $verifiedTxId;
            $lockedOrder->save();

            $alreadySettled = $lockedOrder->local_status === 'SETTLED';

            if ($isSettled && ! $alreadySettled) {
                $this->walletLedger->creditTopup($lockedOrder, "topup:{$lockedOrder->order_id}");
                $lockedOrder->refresh();
            } elseif (! $alreadySettled && isset($terminalFailureMap[$verifiedStatus])) {
                $lockedOrder->forceFill([
                    'local_status' => $terminalFailureMap[$verifiedStatus],
                ])->save();
            }

            return [
                'order_id' => $lockedOrder->order_id,
                'status' => $lockedOrder->local_status,
                'provider_status' => $lockedOrder->provider_status,
                'already_processed' => $alreadySettled,
            ];
        });

        $event->forceFill([
            'signature_valid' => true,
            'status_api_verified' => true,
            'processing_status' => 'PROCESSED',
            'processed_at' => now(),
        ])->save();

        return response()->json(['data' => $result], 200);
    }
}
