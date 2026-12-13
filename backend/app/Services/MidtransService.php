<?php

namespace App\Services;

use App\Exceptions\PaymentProviderUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class MidtransService
{
    public function chargeTopup(
        string $orderId,
        int $amountIdr,
        string $paymentMethod,
        ?string $bankCode = null,
    ): array {
        $payload = match ($paymentMethod) {
            'qris' => [
                'payment_type' => 'qris',
                'transaction_details' => [
                    'order_id' => $orderId,
                    'gross_amount' => $amountIdr,
                ],
            ],
            'va' => $bankCode === 'permata'
                ? [
                    'payment_type' => 'permata',
                    'transaction_details' => [
                        'order_id' => $orderId,
                        'gross_amount' => $amountIdr,
                    ],
                ]
                : [
                    'payment_type' => 'bank_transfer',
                    'transaction_details' => [
                        'order_id' => $orderId,
                        'gross_amount' => $amountIdr,
                    ],
                    'bank_transfer' => [
                        'bank' => $bankCode,
                    ],
                ],
            default => throw new \InvalidArgumentException("Unsupported payment method: {$paymentMethod}"),
        };

        try {
            $response = $this->client()->post($this->baseUrl().'/v2/charge', $payload);
        } catch (ConnectionException $e) {
            throw new PaymentProviderUnavailableException(
                'Midtrans API connection failed.',
                0,
                $e,
                ambiguousOutcome: true,
            );
        }

        if ($response->serverError()) {
            throw new PaymentProviderUnavailableException(
                "Midtrans charge endpoint returned HTTP {$response->status()}.",
                0,
                null,
                ambiguousOutcome: true,
            );
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new PaymentProviderUnavailableException(
                'Midtrans charge returned an invalid JSON payload.',
                0,
                null,
                ambiguousOutcome: true,
            );
        }

        $statusCode = (string) ($body['status_code'] ?? $response->status());
        if ($response->clientError() || ! in_array($statusCode, ['200', '201'], true)) {
            $isAmbiguousStatus = (int) $statusCode >= 500;
            throw new PaymentProviderUnavailableException(
                sprintf('Midtrans charge rejected (%s): %s', $statusCode, (string) ($body['status_message'] ?? 'unknown')),
                0,
                null,
                ambiguousOutcome: $isAmbiguousStatus,
            );
        }

        return $body;
    }

    public function getTransactionStatus(string $orderId): array
    {
        try {
            $response = $this->client()->get($this->baseUrl()."/v2/{$orderId}/status");
        } catch (ConnectionException $e) {
            throw new PaymentProviderUnavailableException('Midtrans status API connection failed.', 0, $e);
        }

        if ($response->serverError() || $response->status() === 401) {
            throw new PaymentProviderUnavailableException(
                "Midtrans status API returned HTTP {$response->status()}."
            );
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new PaymentProviderUnavailableException('Midtrans status API returned an invalid JSON payload.');
        }

        return $body;
    }

    public function verifyWebhookSignature(
        string $orderId,
        string $statusCode,
        string $grossAmount,
        string $providedSignatureKey,
    ): bool {
        if ($providedSignatureKey === '') {
            return false;
        }

        $activeKey = $this->resolveWebhookSignatureKey();
        if ($activeKey === '') {
            return false;
        }

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$activeKey);

        return hash_equals($expected, $providedSignatureKey);
    }

    private function resolveWebhookSignatureKey(): string
    {
        $signatureSecretKey = trim((string) config('services.midtrans.signature_secret_key', ''));
        if ($signatureSecretKey !== '') {
            return $signatureSecretKey;
        }

        // Deprecated legacy fallback when MIDTRANS_SIGNATURE_SECRET_KEY is not configured.
        $legacyWebhookKey = trim((string) config('services.midtrans.webhook_server_key', ''));
        if ($legacyWebhookKey !== '') {
            return $legacyWebhookKey;
        }

        // Explicit opt-in legacy fallback using MIDTRANS_SERVER_KEY.
        $allowServerKeyFallback = filter_var(
            config('services.midtrans.allow_server_key_webhook_fallback', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if ($allowServerKeyFallback) {
            return $this->serverKey();
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    public function extractPaymentDetails(string $paymentMethod, ?string $bankCode, array $chargeResponse): array
    {
        $expiresAt = $chargeResponse['expiry_time'] ?? null;

        if ($paymentMethod === 'qris') {
            $qrUrl = null;
            foreach (($chargeResponse['actions'] ?? []) as $action) {
                if (is_array($action) && in_array($action['name'] ?? '', ['generate-qr-code', 'generate-qr-code-v2'], true)) {
                    $qrUrl = $action['url'] ?? null;
                    break;
                }
            }

            return array_filter([
                'qr_code_url' => $qrUrl,
                'qr_string' => $chargeResponse['qr_string'] ?? null,
                'expires_at' => $expiresAt,
            ], static fn ($v) => $v !== null);
        }

        $vaNumber = $chargeResponse['permata_va_number']
            ?? ($chargeResponse['va_numbers'][0]['va_number'] ?? null);
        $resolvedBank = $chargeResponse['va_numbers'][0]['bank'] ?? $bankCode;

        return array_filter([
            'bank_code' => $resolvedBank,
            'va_number' => $vaNumber,
            'expires_at' => $expiresAt,
        ], static fn ($v) => $v !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public function sanitizeWebhookPayload(array $payload): array
    {
        $allowedKeys = [
            'order_id',
            'transaction_id',
            'transaction_status',
            'transaction_time',
            'settlement_time',
            'status_code',
            'status_message',
            'gross_amount',
            'currency',
            'payment_type',
            'fraud_status',
        ];

        $sanitized = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $payload)) {
                $sanitized[$key] = $payload[$key];
            }
        }

        return $sanitized;
    }

    private function client(): PendingRequest
    {
        $serverKey = $this->serverKey();
        if ($serverKey === '') {
            throw new PaymentProviderUnavailableException('MIDTRANS_SERVER_KEY is not configured.');
        }

        return Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.midtrans.timeout_seconds', 15));
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.midtrans.core_api_base_url'), '/');
    }

    private function serverKey(): string
    {
        return trim((string) config('services.midtrans.server_key', ''));
    }
}
