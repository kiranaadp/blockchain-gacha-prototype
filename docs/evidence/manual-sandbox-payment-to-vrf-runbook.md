# Manual Sandbox Payment-to-Live-Testnet Draw Runbook

**Status:** prepared procedure; live integrated run not yet performed.

## Goal

Demonstrate that a real Midtrans Sandbox BCA VA settlement credits a specific Laravel wallet, and that the same credited wallet funds a subsequent pull whose draw is fulfilled by the deployed Base Sepolia contract.

## Safety and preconditions

- Use Midtrans Sandbox only; do not use a real bank transfer or real-money account.
- Use a dedicated test account and a test wallet with no unrelated activity.
- Confirm the Laravel app points to Midtrans Sandbox and the intended Base Sepolia contract.
- Confirm the active on-chain configuration hash/version matches the active Laravel configuration.
- Confirm the registered machine is active and the machine QR/session endpoint is reachable.
- Confirm the relayer holds DRAW_RELAYER_ROLE and the backend signer holds BACKEND_SIGNER_ROLE.
- Confirm the Chainlink VRF v2.5 subscription has sufficient balance and the deployed contract is an authorized consumer.
- Never place private keys, server keys, VA numbers, access tokens, or personal data in screenshots, Git, or the paper.

## Procedure

1. Register a dedicated test player and link an EVM test signer.
2. Create one BCA VA Sandbox top-up for a predeclared amount sufficient for the intended number of pulls (for example, 30 × the configured per-pull price). Record the order ID, amount, creation timestamp, and payment method.
3. Complete the payment using the Midtrans Sandbox simulator. Save a redacted screenshot or provider transaction record.
4. Wait for the webhook and verify the Midtrans Status API reconciliation. Confirm the order status is SETTLED and exactly one TOPUP_CREDIT ledger entry exists for that order.
5. Record the wallet's available and reserved balances before the first pull. The credited amount must be traceable to the same order ID and wallet ID.
6. For each pull, create a fresh machine session/nonce, prepare the pull, sign the EIP-712 authorization with the linked test wallet, and confirm it. Record Pull ID, ledger reservation ID, available/reserved balances, and outbox ID.
7. Wait for the outbox worker to submit requestDraw. Record request transaction hash, request block, and VRF request ID.
8. Wait for DrawFulfilled. Record fulfillment transaction hash/block, random word, prize ID, configuration version/hash, and client-observed request-to-fulfillment latency. Recompute the prize with the contract preview method and verify an exact match.
9. Repeat sequentially only while the same settled wallet balance remains sufficient. Do not create parallel draws unless concurrency is the explicit independent variable.
10. At completion, reconcile: initial settled credit = amount reserved/settled + remaining available balance + any separately evidenced refunds. Confirm no duplicate TOPUP_CREDIT or PULL_RESERVE ledger entries.

## Evidence record per run

| Field | Required evidence |
|---|---|
| Payment | Order ID, BCA VA Sandbox transaction ID, amount, SETTLED status, status API verification |
| Wallet | Wallet ID, top-up ledger ID, available/reserved before and after |
| Pull | Pull ID, machine nonce hash, config version/hash, reservation ledger ID |
| Authorization | EIP-712 typed-data hash, player/backend signer addresses (public addresses only) |
| Chain | request tx/block, VRF request ID, fulfillment tx/block |
| Result | random word, prize ID, preview match, draw status |
| Timing | client timestamp and monotonic request-to-fulfillment-detection duration |
| Cost | request/fulfillment gas and effective gas price, Base L1 fee, isolated VRF subscription delta |
| Reconciliation | exact wallet ledger and balance conservation |

## Reporting boundary

A live Sandbox payment and testnet draw are not production transactions. Report the number of completed integrated pulls and every failure/timeout. Do not combine this manual end-to-end measurement with the direct-contract VRF batch runner: they have different execution paths and timing boundaries. The MySQL application integration test uses mocked Midtrans and relayer dependencies and is not a substitute for this live run.


## Current evidence reconciliation (14 December 2026)

The repository has two relevant earlier live experiments, but they must not be joined into one integrated claim:

- Midtrans BCA VA order `GCH-20261213-PNDOPLD4` settled and credited wallet ID 9 with one Rp10,000 `TOPUP_CREDIT` entry (see [midtrans-sandbox-settlement.md](midtrans-sandbox-settlement.md)).
- The browser-to-Base-Sepolia VRF draw `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0` used a separately injected Rp10,000 wallet test fixture (see [browser-vrf-testnet.md](browser-vrf-testnet.md)).

The two earlier records do not prove that the BCA-settled wallet funded that VRF draw. The new MySQL application integration test passed CI Run #46, but it uses a mocked Midtrans Status API and mocked blockchain relayer. It verifies the Laravel/MySQL handoff from a simulated settlement to a reserved pull, not a live integrated settlement-to-VRF transaction.

A live integrated run still requires an operator to create/settle a fresh BCA VA Sandbox top-up in the deployed app, use the same player and wallet for a signed pull, and capture the real request/fulfillment transactions and wallet reconciliation. Keep physical ESP32 testing out of this evidence path.


## Read-only evidence reconciliation after the live run

When a real BCA VA Sandbox order has settled and a pull from the **same player and same wallet** has reached VRF `FULFILLED`, run this command from `backend/` on the deployed/test server:

```bash
php scripts/verify_live_payment_to_vrf.php <MIDTRANS_ORDER_ID> <PULL_ID>
```

The command is read-only. It checks the settlement/webhook flags, matching user and wallet IDs, exactly one top-up credit for the order, exactly one pull reservation for the pull, the draw outbox record, the Base Sepolia chain ID, the fulfilled draw record, request/fulfillment transaction hashes, VRF request ID, and wallet-to-ledger balance reconciliation. It emits JSON and exits non-zero if a required check fails.

Use a fresh test player wallet whose opening balance is zero for the strict ledger-total reconciliation. If the wallet has pre-existing manually seeded funds, document the opening balance separately rather than treating the ledger-total mismatch as a transaction failure. The command reads Laravel/MySQL records only; independently cross-check both transaction hashes and the fulfillment state using the public audit endpoint or Base Sepolia explorer before using the result in the paper.

This verifier does not create or settle a Midtrans transaction, submit a pull, run a relayer, or trigger VRF. Those operations still need to occur in the application/testnet environment using authorized accounts. Never put private keys or Midtrans server keys in the runbook or research artifact.


## On-chain verification after database reconciliation

After the PHP verifier reports a matching same-wallet order and pull, independently verify the Base Sepolia request and fulfillment events with the read-only contract script from `contracts/`:

```bash
LIVE_PULL_ID=0x... \
LIVE_REQUEST_TX_HASH=0x... \
LIVE_FULFILLMENT_TX_HASH=0x... \
GACHA_CONTRACT_ADDRESS=0x... \
npm run verify:live-draw
```

The script uses the configured `BASE_SEPOLIA_RPC_URL` and the Base Sepolia Hardhat network. It requires `DEPLOYER_PRIVATE_KEY` only because that network profile is configured with an account; it never signs or sends a transaction. It checks both transaction receipts, the exact `DrawRequested` and `DrawFulfilled` events for the Pull ID, matching VRF request ID, stored FULFILLED state, random word, prize ID, configuration version/hash, and the contract's `previewPrizeForRandomWord` result. It outputs a JSON evidence file with block numbers, timestamps, gas used, effective gas price, and Base L1 fee when exposed by the RPC provider.

Preserve this JSON together with the PHP verifier output and redacted Midtrans Sandbox order evidence. The DB verifier ties the top-up and reservation to the same wallet; the on-chain verifier independently proves the draw event/state. Only matching IDs across both reports support the integrated claim. Neither verifier submits or modifies any transaction.
