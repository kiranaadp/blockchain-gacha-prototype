# Research Baseline Audit — KapsulChain

**Audit date:** 14 December 2026 (Asia/Jakarta)  
**Repository:** https://github.com/kiranaadp/blockchain-gacha-prototype  
**Audited branch:** `main`  
**Audited HEAD:** `7f3a0645de98b406e42f01d0663c5cfd7c74dea3`  
**Audit branch:** `research/baseline-audit` (created from the audited HEAD)

## 1. Purpose and scope

This document records the repository state used as the starting point for the next research revision. It distinguishes implementation code, documentation snapshots, automated CI, manual Sandbox/testnet experiments, local simulations, and tests that have not yet been conducted.

This is a repository audit. It is not an independent reproduction of the experiments, and it does not independently validate all BaseScan or Midtrans records.

## 2. Version map

| Reference | Role | Audit finding |
|---|---|---|
| `7297b420143c19e7216719086e785dbb6c7ee24b` | Phase 3.3.4 implementation baseline | Identified by the repository evidence as the implementation/CI baseline (Run #17). |
| `97d9db42963e2b99f8f5e0a75c8bebd71904762e` | Phase 3.3.5 documentation synchronization | Documentation/evidence update (Run #18). |
| `7f3a0645de98b406e42f01d0663c5cfd7c74dea3` | Phase 3.3.6 research-baseline documentation snapshot | Current `main` HEAD; Run #19 is attached to this exact commit. |

The comparison from `7297b420...` to `7f3a0645...` contains two commits and four changed files: `README.md`, `docs/KAPSULCHAIN_LARAVEL_INTEGRATION.md`, `docs/VERIFICATION_EVIDENCE.md`, and `docs/evidence/browser-vrf-testnet.md`. The changed files are documentation files; no application or smart-contract source file changed in this range.

**Interpretation:** use `7297b420...` to identify the implementation baseline, and `7f3a0645...` to identify the current repository/documentation snapshot. Do not describe all three references as separate software implementation versions.

## 3. CI verification of the current repository snapshot

GitHub Actions Run [#19 / 49116801701](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49116801701) was triggered by a push to `main`, used HEAD `7f3a0645...`, and completed successfully on 13 December 2026. The workflow reports three successful jobs.

| Job | Verified result in Run #19 | What it establishes | What it does not establish |
|---|---|---|---|
| Smart Contracts | 20 passing: 11 Solidity and 9 Node.js tests | Automated contract/build/type-check suite passed in CI. | Does not establish repeated live Chainlink VRF performance or statistical fairness. |
| Backend | 41 PHPUnit tests, 631 assertions; 4 Playwright tests passed; Vite build completed | Automated backend and browser test suites passed in CI. | Does not establish MySQL concurrency when PHPUnit is configured for SQLite; Playwright is not a live Midtrans settlement or live VRF test. |
| IoT firmware and MQTT | MQTT QoS 1 self-test passed; PlatformIO `pio run` completed with `[SUCCESS]` | Broker-harness self-test passed and firmware compiled in CI. | Does not establish NVS operation, sensor accuracy, motor operation, power-cycle recovery, or physical dispensing on an ESP32 board. |

Run #19 artifact: [playwright-e2e-artifacts, ID 16678200168](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49116801701), 702,107 bytes.

### Documentation synchronization issue

The current `docs/VERIFICATION_EVIDENCE.md` summarizes Run #17 and Run #18 in its CI section, while Run #19 validates the current HEAD `7f3a0645...`. The new Run #19 evidence should be added to that document or referenced from it in a later documentation update. Run #19 is a CI validation of the repository snapshot; it is not a rerun of the manual Midtrans settlement or the historical testnet VRF experiments.

## 4. Evidence categories and verified scope

### 4.1 Midtrans BCA Virtual Account Sandbox

The repository documents order `GCH-20261213-PNDOPLD4` for IDR 10,000. The BCA VA Sandbox simulator completed the payment; the webhook and Status API checks were recorded as valid; the local order changed from `PENDING` to `SETTLED`; and one `TOPUP_CREDIT` ledger entry moved the wallet balance from IDR 0 to IDR 10,000. Two manual webhook replays returned `already_processed = true` without creating an additional credit.

This is a Sandbox payment experiment, not a real-money transaction. The two manual replay attempts are distinct from the automated PHPUnit test that uses `Http::fake()` for 35 webhook replays.

Source: [midtrans-sandbox-settlement.md](evidence/midtrans-sandbox-settlement.md).

### 4.2 QRIS Sandbox

The repository records charge creation and pending/expiry notifications, but the QRIS simulator returned `Transaction is unsuccessful.`. No successful QRIS settlement or wallet credit is documented.

Source: [midtrans-sandbox-settlement.md](evidence/midtrans-sandbox-settlement.md).

### 4.3 Script-based Base Sepolia VRF experiment

The script-based testnet experiment is separate from the browser-based experiment. The evidence document records:

- Pull ID: `0x32136aacd7e81a055f239b155ec5bb4573c4472c01575ee34f00d594a945b067`
- Request transaction: `0xde39ee9f9ff2572970a2ffea51f6192c12525b4b6238608526fb3ff0bf00d365`, block 70,035,790.
- Fulfillment transaction: `0xdbd82b9f290765c49d3ec03a985597ba68aa75dbf0e9237a331263679642cbe2`, block 70,035,801.
- Recorded client-observed duration: 6,839 ms.
- The script starts its timer immediately before `requestDraw()`, waits for the request receipt, polls draw status every three seconds, and stops the timer when a poll first observes status `FULFILLED`.
- The prize preview/re-verification call occurs **after** the timer is stopped. Therefore, 6,839 ms must not be described as including re-verification.
- The script logs a duration, not absolute start/end timestamps. This is one observation, not a latency distribution.

The measurement is an end-to-end script-observed request-to-fulfillment-detection duration, not pure on-chain execution time.

Source: `contracts/scripts/testnet-vrf-draw.ts` and Section 2 of [VERIFICATION_EVIDENCE.md](VERIFICATION_EVIDENCE.md).

### 4.4 Browser-based Base Sepolia VRF experiment

The browser-based experiment is a separate execution with a different Pull ID and transaction pair:

- Chain ID: 84532 (Base Sepolia).
- Contract: `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281`.
- Pull ID: `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0`.
- Request transaction: `0x2a2ad50353427f55431791f4250e1234d49b01295d6ddbfc984c9712244f3d89`, block 71,215,992.
- Fulfillment transaction: `0x2987d67c6528912a9b14881454be8c226c78fe0954bdcdd2972d9e8a924ad68b`, block 71,216,013.
- Browser used Chromium with an injected EIP-1193 test provider; it was not a manual MetaMask GUI interaction.
- The wallet's IDR 10,000 balance was inserted as a test fixture, not sourced from the separate BCA VA experiment.
- The draw reached `FULFILLED` and the documented Public Audit fields matched the documented on-chain read.
- No latency value is recorded for this browser execution.
- The dispense job remained `PREPARED`; reserved balance remained IDR 10,000. Physical dispensing was not completed.

The repository documentation is supporting evidence. This audit has not independently reproduced the browser flow or independently re-read the transactions from a block explorer.

Source: [browser-vrf-testnet.md](evidence/browser-vrf-testnet.md).

### 4.5 Local prize-mapping and gas simulation

The local Hardhat script reports 100 deterministic test vectors with 100 matching prize IDs. The random words are derived deterministically from `keccak256("vrf-seed-${i}")`, and the contract's VRF callback is driven by `fulfillRandomWordsWithOverride()` on the local network.

The result supports mapping consistency for those local test vectors. It is not 100 live VRF draws, not a statistical goodness-of-fit experiment, and not evidence of system-wide fairness.

The same script reports:

| Local Hardhat metric | Median gas | P95 gas |
|---|---:|---:|
| Request | 411,367 | 411,379 |
| Fulfillment | 128,253 | 129,125 |

These are local simulation gas measurements. They are not a Rupiah-denominated production cost and must not be treated as such. The sum of the two medians is not automatically the median of per-draw total gas.

The contract uses modulo reduction (`randomWord % totalWeight`). Statistical modulo bias should be discussed; no rejection-sampling implementation is recorded in this baseline.

Source: `contracts/scripts/run-technical-tests-onchain.ts`, `contracts/contracts/GachaAuditDraw.sol`, and Section 2 of [VERIFICATION_EVIDENCE.md](VERIFICATION_EVIDENCE.md).

## 5. Critical implementation-to-test alignment findings

### 5.1 SQLite versus MySQL

- `backend/phpunit.xml` sets `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`.
- The CI workflow installs SQLite extensions and runs PHPUnit using that configuration.
- `WalletLedgerService` uses `DB::transaction()` and `lockForUpdate()` on wallet rows.
- The source implementation therefore contains row-locking logic, but the current PHPUnit/CI evidence does not establish its behavior under concurrent MySQL/InnoDB transactions.

**Required follow-up:** execute the balance and concurrency scenarios against MySQL/InnoDB using independent concurrent connections. Until then, phrase MySQL row-locking behavior as implemented but not yet empirically validated by the existing PHPUnit suite.

### 5.2 MQTT event counters

The self-test records eight QoS 1 publish events and seven acknowledgement events. The harness increments these counters independently and does not correlate every PUBLISH to a specific PUBACK by packet identifier/topic/client. Its pass condition checks offline persistent-session redelivery and a minimum PUBACK threshold (`pubacks >= 5`), not an 8-of-8 acknowledgment ratio.

Do not report an 87.5% delivery success rate. The existing harness does not provide a full per-message expected/received/acknowledged/duplicate/processed/actuator-execution matrix. The test is broker/software evidence, not physical actuator evidence.

Source: `iot/mqtt-e2e/qos1-broker-harness.mjs`.

### 5.3 Firmware and hardware

PlatformIO build success means the firmware compiled in the CI environment. The MQTT self-test uses a software broker and a simulator. No physical-board evidence is recorded for NVS persistence across power cycles, IR sensor accuracy, actuator movement, duplicate physical dispensing, or recovery after power interruption.

### 5.4 External signer and usability

The browser implementation uses an external/injected EVM signer flow. The test wallet in the documented browser experiment does not establish usability for ordinary users. No participant-based usability result or SUS score is recorded.

## 6. Work not yet evidenced in the audited baseline

The following are pending and must not appear as completed results unless new evidence is added:

1. MySQL/InnoDB concurrent balance validation using separate connections.
2. 30–50 repeated live VRF experiments with consistently captured latency and failure metrics.
3. Integrated payment-to-draw repetitions that use the exact balance credited by the same Sandbox payment flow.
4. 10,000-sample prize-distribution evaluation and a reported goodness-of-fit analysis.
5. Rupiah-denominated request/VRF/network cost calculation with dated and traceable exchange/gas assumptions.
6. Fair, empirically equivalent benchmarks for database, commit-reveal, and hybrid baselines.
7. Physical ESP32, actuator, and sensor tests.
8. QRIS successful settlement.
9. Participant-based usability evaluation.

The target repetition counts in the revision plan are proposed experiment-design targets, not publication standards and not existing results.

## 7. Manuscript files not audited in this repository pass

The latest Word manuscript, its embedded figures, and Word core/custom metadata were not available as repository files in this audit session. Their content and metadata cannot be confirmed here. They must be checked against this repository baseline when the current DOCX is supplied.

## 8. Baseline decision for the next revision stage

For the next code/evidence work:

- **Implementation reference:** `7297b420143c19e7216719086e785dbb6c7ee24b`.
- **Current repository/documentation snapshot:** `7f3a0645de98b406e42f01d0663c5cfd7c74dea3`.
- **Latest CI validation of that snapshot:** [Run #19](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49116801701).

Keep this distinction in future evidence tables and manuscript references. Do not rewrite historical experiment records; add new dated records for every new test run.


## Addendum — Extended pre-submission verification (14 December 2026)

This addendum records evidence added on the separate branch `research/mysql-concurrency-tests`; it does not change the historical `main` baseline described above.

### MySQL/InnoDB and webhook replay

- GitHub Actions [Run #25](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49211340840) completed with all three jobs successful.
- The dedicated MySQL 8.4/InnoDB suite completed with `OK (2 tests, 966 assertions)`.
- It retains the existing independent-process concurrency cases: 100 insufficient-balance attempts; 30 groups of ten competing workers against IDR 10,000 and IDR 50,000; and 30 groups of ten duplicate Pull ID/idempotency-key retries.
- It adds 100 sequential synthetic settlement webhook POST replays through the Laravel endpoint. The Midtrans Status API response is mocked; all 100 responses succeeded and exactly one IDR 10,000 TOPUP_CREDIT was created in MySQL.
- This 100-replay case is not 100 live Midtrans Sandbox transactions or provider-originated webhook deliveries. The separate BCA VA Sandbox experiment remains one actual settlement with two manual webhook replays.

### Local prize-mapping distribution

- A reproducible 10,000-vector experiment was added at `contracts/scripts/evaluate-prize-distribution.mjs` and executed in CI.
- For the local v2 reference weights 50/30/15/5, observed counts were 4,990 / 3,071 / 1,441 / 498. Pearson chi-square was 4.029 with 3 degrees of freedom and approximate p = 0.25834963.
- Inputs are deterministic SHA-256-derived test vectors, not Chainlink VRF outputs. The result is not proof of fairness or unpredictability and does not describe the currently active Base Sepolia configuration. Details: [prize-mapping-distribution.md](evidence/prize-mapping-distribution.md).

### Remaining work not evidenced

1. 30–50 repeated live Base Sepolia VRF draws and their latency distribution.
2. Integrated payment-to-draw repetitions using the exact balance credited by the same BCA VA Sandbox settlement.
3. A traceable per-pull cost model. It requires complete Base request receipt fees (including L1 data fee), isolated Chainlink subscription billing deltas, and explicit production assumptions; testnet token amounts are not production Rupiah costs.
4. Equivalent empirical benchmarks for database-only, commit-reveal, and hybrid approaches. The current baseline comparison remains qualitative.
5. Participant-based usability evaluation; no participant data has been collected.
6. QRIS successful Sandbox settlement.
7. Physical ESP32, actuator, and sensor testing remains excluded from the present work by the author’s instruction.

A repeatable live VRF batch runner and procedure are available at `contracts/scripts/testnet-vrf-batch.ts` and [vrf-repeat-experiment-procedure.md](evidence/vrf-repeat-experiment-procedure.md). The runner has not been executed because it requires the authorized relayer key and funded VRF subscription.
