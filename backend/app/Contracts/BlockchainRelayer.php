<?php

namespace App\Contracts;

interface BlockchainRelayer
{
    /**
     * Compute EIP-712 typed_data_hash, verify player signature (when provided),
     * and sign PullAuthorization with BACKEND_SIGNER_KEY (when provided).
     *
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>
     */
    public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array;

    /**
     * Submit requestDraw(auth, playerSig, backendSig) on-chain.
     *
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>
     */
    public function submitDraw(array $auth, string $playerSignature, string $backendSignature): array;

    /**
     * Submit recordRefund(pullId, amountIdr, ledgerEntryHash, reasonHash) on-chain.
     *
     * @return array<string, mixed>
     */
    public function recordRefund(string $pullId, int $amountIdr, string $ledgerEntryHash, string $reasonHash): array;

    /**
     * Read draw status and DrawFulfilled metadata from the contract.
     *
     * @return array<string, mixed>
     */
    public function syncDraw(string $pullId, ?int $fromBlock = null): array;

    /**
     * Cancel a timed-out PENDING VRF draw on-chain via cancelPendingDraw().
     *
     * @return array<string, mixed>
     */
    public function cancelPendingDraw(string $pullId, string $reasonHash): array;

    /**
     * Verify an EIP-191 personal_sign ownership signature for signer linking.
     *
     * @return array<string, mixed>
     */
    public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array;
}
