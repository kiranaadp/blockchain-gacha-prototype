# Repeated Base Sepolia VRF Experiment Procedure

**Status:** runner implemented; live repeated execution not yet performed.
**Target:** 30 sequential draws by default (configurable up to 50).

## Purpose and measurement

The runner submits a fresh requestDraw for each sample to the deployed GachaAuditDraw contract, waits for the Chainlink VRF callback, and records request/fulfillment transaction evidence. Latency is measured with a monotonic clock from immediately before request submission until the first polling cycle observes FULFILLED. The recorded duration includes request receipt waiting and polling delay; it is not pure on-chain execution time.

The output records, per sample:
- Pull ID and VRF request ID.
- Request and fulfillment transaction hashes and block numbers.
- Request and fulfillment gas used and effective gas price from their receipts.
- Chainlink subscription LINK/native balance immediately before and after each draw, including the observed billing delta.
- Random word, prize ID, configuration hash, and contract-preview match.
- Client-observed latency in milliseconds.
- Failure or timeout state, with partial results persisted after every sample.

The output does not contain private keys. Fulfillment receipt fees are retained as receipt data only; they must not be substituted for Chainlink subscription billing. The runner samples the subscription balance before and after each draw. This delta is attributable to the draw only if no unrelated request, funding, or withdrawal uses the same subscription during the measurement window.

## Prerequisites

- Base Sepolia RPC access.
- DEPLOYER_PRIVATE_KEY configured for an account holding DRAW_RELAYER_ROLE.
- GACHA_CONTRACT_ADDRESS pointing to the deployed contract.
- The configured machine (default GACHA-001) registered and active.
- An active prize configuration.
- VRF_SUBSCRIPTION_ID for the deployed Chainlink VRF v2.5 subscription, funded with sufficient testnet LINK and with the deployed contract authorized as a consumer.
- BACKEND_SIGNER_KEY if the backend signer is not the relayer account. The key must correspond to BACKEND_SIGNER_ROLE.

An optional TEST_PLAYER_PRIVATE_KEY can be supplied. If omitted, the runner uses a configured secondary network account when available, or generates an ephemeral local signer for the player authorization. This remains a direct contract test and does not create or debit a Laravel wallet balance.

## Run

From contracts/:

```bash
npm ci
cp .env.example .env
# Fill the required Base Sepolia RPC, relayer key, contract address,
# and signer settings in .env. Never commit .env.
npm run typecheck
VRF_BATCH_SAMPLES=30 npm run vrf:batch
```

Optional environment variables:

| Variable | Default | Meaning |
|---|---:|---|
| VRF_BATCH_SAMPLES | 30 | Number of sequential draws; accepted range 1–50. |
| VRF_POLL_TIMEOUT_MS | 300000 | Maximum wait per VRF fulfillment. |
| VRF_POLL_INTERVAL_MS | 3000 | Poll interval. |
| VRF_BATCH_OUTPUT | vrf-batch-results.json | Local JSON evidence output path. |
| INITIAL_MACHINE_CODE | GACHA-001 | Registered machine code. |
| VRF_SUBSCRIPTION_ID | required | Chainlink VRF v2.5 subscription ID used by the deployed contract. |

The runner stops after a timed-out sample and preserves partial output. Review the pending request before retrying; do not blindly create another draw for the same business transaction. For any cost analysis, retrieve the full Base request receipt fee including its L1 data component and keep it separate from the Chainlink subscription balance delta. Testnet token amounts are not production Rupiah costs; a production cost model requires mainnet fee observations and dated conversion assumptions.

## Evidence boundary

This runner measures repeated live testnet contract draws only. It does not demonstrate:
- A payment-to-draw transaction funded by the same Midtrans settlement.
- Production latency or production Rupiah cost.
- Statistical fairness from 30–50 VRF outputs.
- Physical ESP32 dispensing or device reliability.

Do not include results in the paper until the JSON output, transaction receipts, and VRF subscription billing evidence have been reviewed and archived.