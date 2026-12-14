# Pre-registered Comparative Benchmark Protocol

**Status:** protocol prepared; measurements not yet collected.

## Research question

Compare three approaches for recording and verifying a paid gacha draw:

1. **Database-only baseline:** one relational transaction reserves the wallet amount, stores a draw request and prize result, and writes an append-only audit row. Randomness is supplied by a server-side CSPRNG; this baseline is not cryptographically verifiable by the player.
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
- The current repository contains no equivalent commit-reveal implementation or controlled baseline runner. Until those exist and are tested, retain only a qualitative architecture comparison in the paper.
