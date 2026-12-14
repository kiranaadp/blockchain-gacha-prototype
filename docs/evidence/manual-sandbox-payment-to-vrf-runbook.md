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
