<?php

namespace App\Services;

use App\Contracts\BlockchainRelayer;
use App\Exceptions\BlockchainRelayerException;
use Symfony\Component\Process\Process;

class ViemBlockchainRelayer implements BlockchainRelayer
{
    /**
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>
     */
    public function signAuthorization(array $auth, ?string $playerSignature = null, bool $signAsBackend = false): array
    {
        $backendSignerKey = null;
        if ($signAsBackend) {
            $backendSignerKey = trim((string) config('services.blockchain.backend_signer_key', ''));
            if ($backendSignerKey === '') {
                throw new BlockchainRelayerException('BACKEND_SIGNER_KEY is not configured.');
            }
        }

        return $this->invoke('sign-auth', [
            'chainId' => $this->chainId(),
            'contractAddress' => $this->contractAddress(),
            'auth' => $auth,
            'playerSignature' => $playerSignature,
            'backendSignerKey' => $backendSignerKey,
        ]);
    }

    /**
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>
     */
    public function submitDraw(array $auth, string $playerSignature, string $backendSignature): array
    {
        $relayerKey = trim((string) config('services.blockchain.relayer_private_key', ''));
        if ($relayerKey === '') {
            throw new BlockchainRelayerException('RELAYER_PRIVATE_KEY is not configured.');
        }

        return $this->invoke('submit-draw', [
            'rpcUrl' => $this->rpcUrl(),
            'chainId' => $this->chainId(),
            'contractAddress' => $this->contractAddress(),
            'relayerPrivateKey' => $relayerKey,
            'auth' => $auth,
            'playerSignature' => $playerSignature,
            'backendSignature' => $backendSignature,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function recordRefund(string $pullId, int $amountIdr, string $ledgerEntryHash, string $reasonHash): array
    {
        $refundKey = trim((string) (config('services.blockchain.refund_attestor_key') ?: config('services.blockchain.relayer_private_key')));
        if ($refundKey === '') {
            throw new BlockchainRelayerException('REFUND_ATTESTOR_KEY / RELAYER_PRIVATE_KEY is not configured.');
        }

        return $this->invoke('record-refund', [
            'rpcUrl' => $this->rpcUrl(),
            'chainId' => $this->chainId(),
            'contractAddress' => $this->contractAddress(),
            'refundAttestorKey' => $refundKey,
            'pullId' => $pullId,
            'amountIdr' => $amountIdr,
            'ledgerEntryHash' => $ledgerEntryHash,
            'reasonHash' => $reasonHash,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function syncDraw(string $pullId, ?int $fromBlock = null): array
    {
        return $this->invoke('sync-draw', [
            'rpcUrl' => $this->rpcUrl(),
            'chainId' => $this->chainId(),
            'contractAddress' => $this->contractAddress(),
            'pullId' => $pullId,
            'fromBlock' => $fromBlock,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelPendingDraw(string $pullId, string $reasonHash): array
    {
        $operatorKey = trim((string) (config('services.blockchain.operator_private_key') ?: config('services.blockchain.relayer_private_key')));
        if ($operatorKey === '') {
            throw new BlockchainRelayerException('OPERATOR_PRIVATE_KEY / RELAYER_PRIVATE_KEY is not configured.');
        }

        return $this->invoke('cancel-draw', [
            'rpcUrl' => $this->rpcUrl(),
            'chainId' => $this->chainId(),
            'contractAddress' => $this->contractAddress(),
            'operatorPrivateKey' => $operatorKey,
            'pullId' => $pullId,
            'reasonHash' => $reasonHash,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyPersonalSign(string $expectedAddress, string $message, string $signature): array
    {
        return $this->invoke('verify-personal-sign', [
            'expectedAddress' => $expectedAddress,
            'message' => $message,
            'signature' => $signature,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function signPersonalMessage(string $privateKey, string $message): array
    {
        return $this->invoke('sign-personal', [
            'privateKey' => $privateKey,
            'message' => $message,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function invoke(string $command, array $payload): array
    {
        $nodeBinary = (string) config('services.blockchain.node_binary', 'node');
        $script = (string) config('services.blockchain.relayer_script');
        if (! is_file($script)) {
            throw new BlockchainRelayerException("Blockchain relayer script not found at {$script}.");
        }

        $process = new Process([$nodeBinary, $script, $command]);
        $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
        $process->setTimeout((int) config('services.blockchain.timeout_seconds', 60));
        $process->run();

        if (! $process->isSuccessful()) {
            $err = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            throw new BlockchainRelayerException("Relayer command '{$command}' failed: {$err}");
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        if (! is_array($decoded)) {
            throw new BlockchainRelayerException("Relayer command '{$command}' returned invalid JSON.");
        }

        return $decoded;
    }

    private function rpcUrl(): string
    {
        $url = trim((string) config('services.blockchain.rpc_url', ''));
        if ($url === '') {
            throw new BlockchainRelayerException('RPC_URL is not configured.');
        }

        return $url;
    }

    private function chainId(): int
    {
        return (int) config('services.blockchain.chain_id', 84532);
    }

    private function contractAddress(): string
    {
        $address = trim((string) config('services.blockchain.contract_address', ''));
        if ($address === '') {
            throw new BlockchainRelayerException('GACHA_CONTRACT_ADDRESS is not configured.');
        }

        return $address;
    }
}
