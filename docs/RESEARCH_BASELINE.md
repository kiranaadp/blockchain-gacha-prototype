# RESEARCH_BASELINE — KapsulChain Hybrid Gacha Prototype

**Baseline date:** 14 December 2026  
**Repository:** https://github.com/kiranaadp/blockchain-gacha-prototype  
**Baseline source commit:** `953dd46e8faba7e444d804e3bc1bb7ddd0480726`  
**Branch at freeze:** `research/mysql-concurrency-tests`  
**Purpose:** Freeze the implementation and evidence boundary used for the accompanying paper revision.

## 1. Scope of the frozen snapshot

This baseline records the source state and the research evidence available at the date above. It is not a statement that every planned experiment has been completed. The full repository snapshot at the source commit is the controlling artifact; this file summarizes the status relevant to the paper.

## 2. Verified implementation and automated tests

- Solidity/Node.js smart-contract test suite: 20 passing tests (11 Solidity and 9 Node.js); build and TypeScript typecheck passed.
- Existing Laravel PHPUnit suite: 41 tests and 631 assertions on SQLite in-memory.
- Playwright browser suite: four tests passed.
- Dedicated MySQL 8.4/InnoDB suite: three tests and 983 assertions, comprising wallet reservation/concurrency, synthetic webhook replay, and a mocked payment-to-pull application integration test.
- ESP32 firmware: PlatformIO build passed.
- MQTT software broker self-test passed. The harness counted eight QoS 1 PUBLISH events and seven aggregate acknowledgement events separately; it did not correlate ACKs to packet identifiers and therefore does not provide a message-level delivery ratio.

## 3. MySQL/InnoDB test scenarios

The reservation test covers:
1. One normal IDR 10,000 reservation against an IDR 10,000 balance.
2. One hundred insufficient-balance attempts of IDR 10,000 against an IDR 5,000 balance; all are rejected without changing the balance or creating a ledger row.
3. Thirty groups of ten independent PHP workers competing for an IDR 10,000 balance; each group records one reservation and nine insufficient-balance results.
4. Thirty groups of ten independent PHP workers competing for an IDR 50,000 balance; each group records five reservations and five insufficient-balance results.
5. Thirty groups of ten concurrent retries using the same Pull ID and idempotency key per group; each group resolves to one ledger row.

The test asserts wallet conservation and ledger-row counts. It does not publish separate deadlock counts or retry counts; absence of such metrics must not be interpreted as proof that deadlocks cannot occur.

The synthetic webhook test sends the same signed settlement payload 100 times through the Laravel endpoint while the Midtrans Status API response is mocked. It verifies a single IDR 10,000 wallet credit and one webhook-event row. These are not 100 live provider settlements.

The MySQL payment-to-pull integration test uses one database wallet to exercise simulated BCA VA order creation, a mocked settlement Status API response, pull preparation, reservation, and outbox creation. The blockchain relayer is mocked; no live requestDraw or VRF fulfillment is executed in this test.

## 4. Manual Sandbox and testnet evidence

- Midtrans BCA Virtual Account Sandbox: one IDR 10,000 settlement was verified through the Sandbox simulator and webhook; two replayed settlement notifications did not create additional credits.
- Midtrans QRIS Sandbox: settlement remained blocked; the simulator returned an unsuccessful transaction result.
- Base Sepolia: one browser-to-contract experiment reached VRF FULFILLED using an injected EIP-1193 test wallet and a separately inserted test-fixture balance. This balance did not originate from the BCA VA Sandbox settlement.
- A separate script-based Base Sepolia observation recorded 6,839 ms from immediately before requestDraw submission until the first polling cycle observed FULFILLED. This is one client-observed observation, not a distribution or service-level result.
- A repeated Base Sepolia VRF runner exists but had not been executed at baseline freeze.

## 5. Prize mapping evidence

- A local 100-sample mapping check reported 100/100 matches between the sampled local mapping paths.
- A separate 10,000-vector distribution check used deterministic SHA-256-derived inputs and reference weights 50/30/15/5. Observed counts were 4,990, 3,071, 1,441, and 498; expected counts were 5,000, 3,000, 1,500, and 500. Pearson chi-square was 4.029 with 3 degrees of freedom and approximate p-value 0.25835.
- These deterministic vectors are not Chainlink VRF outputs. The distribution check is not a statistical evaluation of live VRF randomness and does not prove fairness or unpredictability.
- The 100-sample local consistency check and the 10,000-vector distribution check are distinct experiments. No 10,000-case live on-chain-vs-reference equivalence result is claimed in this baseline.

## 6. Architecture benchmark status

A local reference harness had produced database-only MySQL and local-EVM commit-reveal/hybrid measurements. Their measurement boundaries differ: the database path is one MySQL transaction, while the EVM paths include local transaction receipt waits and local VRF-mock fulfillment. They are not comparable end-to-end timings and are excluded from comparative performance claims in the paper. No production fee or Rupiah cost is established.

## 7. Explicitly unverified at baseline freeze

- A repeated live Base Sepolia VRF batch (30–50 draws).
- Thirty live integrated payment-to-draw trials funded by the same settled payment balance.
- Reconciled per-pull VRF cost with actual subscription billing and dated ETH/LINK-to-IDR conversion.
- Successful QRIS Sandbox settlement.
- Physical ESP32 NVS persistence, sensor accuracy, motor actuation, power-loss recovery, and capsule dispensing.
- Participant-based usability results or SUS scores.
- Message-level MQTT PUBACK correlation and a measured delivery-success rate.

## 8. Reproduction and citation

Use the complete repository at the immutable source commit named above when reproducing the baseline. Subsequent implementation changes must be recorded as a new baseline rather than silently attributed to this snapshot.

Suggested citation:

K. A. D. Putri, “KapsulChain Hybrid Gacha Prototype: Research Baseline, 14 December 2026,” software and research artifact, GitHub repository, source snapshot commit `953dd46e8faba7e444d804e3bc1bb7ddd0480726`, 2026.
