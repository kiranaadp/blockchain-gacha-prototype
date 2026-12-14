# Pre-registered Comparative Benchmark Protocol

**Status:** the database-only baseline has completed 100 measured MySQL trials in CI. The commit-reveal/hybrid local EVM runner is still being corrected and has not produced a publishable dataset. The harness distinguishes MySQL application/database timing from local EVM transaction timing.

## Research question

Compare three approaches for recording and verifying a paid gacha draw:

1. **Database-only baseline:** one relational transaction calls the production wallet reservation service, selects a prize with the server-side PHP CSPRNG, and writes a trial row to a temporary MySQL audit table. This is a narrow database transaction baseline, not a complete player workflow or a durable audit-log implementation. Randomness is not cryptographically verifiable by the player.
2. **Commit-reveal baseline:** a server commits to a hash of a secret before the draw; after the draw it reveals the secret and derives the result. The benchmark must implement timeout/abort handling and record reveal verification. This baseline has different trust assumptions from VRF.
3. **Hybrid KapsulChain:** Laravel/MySQL handles fiat payment and wallet accounting; the contract verifies signed authorization, records the draw, requests Chainlink VRF, and emits an auditable fulfillment event.

## Fairness controls

- Run all three on the same machine, database version, OS, and load profile.
- Use the same prize configuration, price, sample count, and payload sizes.
- Warm up each implementation with 20 non-measured trials.
- Run at least 100 measured trials per baseline, in randomized/interleaved order.
- Report median, P95, minimum, maximum, standard deviation, failures, and timeout count.
- Separate database transaction latency, application end-to-end latency, and blockchain request-to-fulfillment latency. Do not combine unlike timing boundaries into one headline number.
- Record CPU, RAM, DB connection count, transaction isolation, cache state, network RTT, RPC endpoint, block number, and software commit for every run.
- Keep testnet fees separate from production estimates. Include Base L2 execution fee plus L1 data fee and Chainlink subscription billing. State FX timestamp and source if converting to IDR.
- Do not call the database-only and commit-reveal approaches equivalent in trust model. The comparison is a trade-off analysis, not a claim that all three provide identical guarantees.

## Metrics

| Dimension | Database-only | Commit-reveal | Hybrid |
|---|---|---|---|
| Request acceptance latency | DB transaction and API response | Commit transaction and API response | API reservation + on-chain request receipt |
| Result availability latency | CSPRNG + DB write | Reveal transaction/verification | VRF fulfillment observation |
| Verification | DB audit log / privileged operator | Public commitment and reveal | Contract state/event and VRF proof path |
| Direct chain cost | None | Commit + reveal transaction fees | Request transaction + subscription billing |
| Operational dependency | DB availability and operator | Secret custody and reveal liveness | RPC, relayer, VRF coordinator/subscription |
| Failure recovery | DB transaction rollback | Reveal timeout/refund policy | Pending VRF timeout/cancel/refund policy |

## Analysis and reporting

- Publish raw anonymized trial records and analysis scripts.
- Report all failed/timeout attempts; do not discard outliers without a predeclared reason.
- Use paired or blocked comparisons where practical; report confidence intervals.
- Do not claim the hybrid is faster or cheaper unless the measured boundary and cost basis are comparable.
- The commit-reveal implementation is a minimal research reference, not a production system. Do not report cross-architecture rankings until its local EVM runner passes and timing boundaries are interpreted separately.


## Executable reference harness (added 14 December 2026)

The repository now contains three runnable reference paths:

- **Database-only:** `backend/scripts/benchmark_database_only.php` runs against MySQL/InnoDB. Each measured sample performs a real `WalletLedgerService::reserveForPull` call, a PHP CSPRNG 70/25/5 prize selection, and a private audit insert in one database transaction.
- **Commit-reveal:** `contracts/contracts/CommitRevealReference.sol` and `contracts/scripts/architecture-reference-benchmark.ts` implement a minimal three-transaction reference: server commitment, player seed contribution, and server reveal.
- **Hybrid:** the same EVM runner deploys `GachaAuditDraw`, signs EIP-712 authorizations, submits `requestDraw`, and fulfills through `LocalVRFCoordinatorV2_5Mock`.

Both runners are configured for 20 warm-up trials and 100 measured trials per architecture in CI. The EVM runner alternates commit-reveal/hybrid order by trial. It records per-sample timings and gas units and summarizes mean, median, P95, min, max, and standard deviation. The MySQL runner records database version, InnoDB engine, transaction isolation, timing samples, and wallet/ledger reconciliation.

### Interpretation boundary

These are **local reference measurements**, not a claim about live Base Sepolia latency, Chainlink VRF billing, fiat payment processing, or production throughput. Database-only is a MySQL transaction measurement. Commit-reveal and hybrid timings are local simulated-EVM measurements. Do not collapse the three numbers into one ranking or imply equivalent trust guarantees. The commit-reveal contract is a minimal comparison model and has a reveal-withholding liveness risk; it is not a production implementation.

The CI job uploads both raw JSON files as part of `playwright-e2e-artifacts`. No numeric benchmark result should be reported until the CI benchmark step completes successfully and the JSON artifacts have been inspected.


## Initial database-only CI result (14 December 2026)

Run [#50](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49216807887), job "Backend Laravel + Real TCP MQTT Broker", successfully executed the database-only benchmark after 20 warm-up and 100 measured draws.

**Environment:** PHP 8.4.28; MySQL 8.4.13; InnoDB; REPEATABLE-READ.

| Metric | Result |
|---|---:|
| Measured samples | 100 |
| Mean | 4.180 ms |
| Median | 2.802 ms |
| P95 | 10.977 ms |
| Minimum | 2.577 ms |
| Maximum | 49.696 ms |
| Standard deviation | 6.235 ms |

Integrity checks passed: 120 total wallet reservations (20 warm-up + 100 measured), 120 ledger rows, 120 audit rows; initial available balance Rp1,200,000, final available Rp0, final reserved Rp1,200,000. The timing includes the Laravel wallet-ledger reservation service, PHP `random_int` prize selection, and private audit insertion in one MySQL transaction. It excludes HTTP, payment provider, blockchain, VRF, and physical device.

This is **one CI-run reference baseline**, not a universal database latency or production throughput claim. It should not be compared directly to a testnet or EVM request-to-fulfillment time. The overall Run #50 is marked failed because the EVM mock benchmark failed; only the preceding MySQL benchmark step passed.

## EVM reference benchmark status

The initial EVM benchmark attempts exposed a bug in the script: an escaped literal newline caused the mock-subscription funding call to remain inside a line comment. This has been fixed, and the script now verifies the funded LINK balance and registered consumer before starting trials. The next CI run must pass all 100 measured trials per EVM architecture before their results are added here.
