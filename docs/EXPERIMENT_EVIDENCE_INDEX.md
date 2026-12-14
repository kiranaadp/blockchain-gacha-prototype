# Experiment Evidence Index

**Evidence date:** 14 December 2026  
**Repository:** https://github.com/kiranaadp/blockchain-gacha-prototype  
**Frozen implementation snapshot:** `953dd46e8faba7e444d804e3bc1bb7ddd0480726`  
**Research baseline record:** [RESEARCH_BASELINE.md](../RESEARCH_BASELINE.md)

This index maps the paper's reported experiments to their source code, test records, and independently inspectable transaction identifiers. It distinguishes test assertions, Sandbox observations, testnet transactions, and software-only checks.

## 1. E1–E5: MySQL/InnoDB scenario evidence

The structured scenario-level result record is available in [e1-e5-mysql-scenario-results.json](e1-e5-mysql-scenario-results.json).

| ID | Experiment | Workload and asserted result | Primary source |
|---|---|---|---|
| E1 | Duplicate settlement webhook | 100 identical signed settlement POSTs; all HTTP 200; one response marked new processing, 99 marked already processed; one Rp10,000 TOPUP_CREDIT; one webhook-event row; wallet available balance Rp0 to Rp10,000. Provider Status API is mocked. | [MidtransWebhookMySqlTest.php](../backend/tests/Integration/MySql/MidtransWebhookMySqlTest.php) |
| E2 | Insufficient-balance attempts | 100 attempts to reserve Rp10,000 against Rp5,000; all rejected; available balance remains Rp5,000; reserved balance remains Rp0; no ledger row. | [WalletLedgerConcurrencyTest.php](../backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php) |
| E3 | Concurrent reservations, Rp10,000 | 30 groups of 10 independent PHP workers; each group produces one reservation and nine insufficient-balance results; final available Rp0, reserved Rp10,000, one reserve-ledger row. | [WalletLedgerConcurrencyTest.php](../backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php) and [worker](../backend/tests/Support/mysql-wallet-concurrency-worker.php) |
| E4 | Concurrent reservations, Rp50,000 | 30 groups of 10 independent PHP workers; each group produces five reservations and five insufficient-balance results; final available Rp0, reserved Rp50,000, five reserve-ledger rows. | [WalletLedgerConcurrencyTest.php](../backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php) and [worker](../backend/tests/Support/mysql-wallet-concurrency-worker.php) |
| E5 | Duplicate Pull ID | 30 groups of 10 independent workers reuse one Pull ID and idempotency key per group; all ten responses return the same ledger entry; one Rp10,000 reservation and one reserve-ledger row per group. | [WalletLedgerConcurrencyTest.php](../backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php) and [worker](../backend/tests/Support/mysql-wallet-concurrency-worker.php) |

A separate normal single-reservation control is also present in `WalletLedgerConcurrencyTest.php`: one Rp10,000 reservation against an initial Rp10,000 balance leaves available Rp0, reserved Rp10,000, and one reserve-ledger row.

### Evidence storage qualification

The tests assert the outcomes above, and the CI run records whether the test suite passed. The current test implementation does **not** persist all 100 HTTP response bodies or every worker response as separate raw JSON/CSV logs. The JSON file linked above is a structured scenario-level record derived from the assertions and test source, not a packet capture or raw response archive. Deadlock counts, retry counts, and deadlock-recovery rates were not separately recorded.

The dedicated MySQL test configuration is [phpunit.mysql.xml](../backend/phpunit.mysql.xml). The relevant CI validation is [CI Run #76](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49218987808), which completed successfully for the three workflow jobs.

## 2. Base Sepolia draw traces

The repository records two separate live Base Sepolia draw experiments. They used different Pull IDs and transaction pairs; their latency/evidence fields must not be conflated.

### 2.1 Script-based live draw (the 6,839 ms observation)

The script-based run is documented in Section 4.C of [VERIFICATION_EVIDENCE.md](VERIFICATION_EVIDENCE.md) and uses [testnet-vrf-draw.ts](../contracts/scripts/testnet-vrf-draw.ts).

| Field | Recorded value |
|---|---|
| Network | Base Sepolia |
| Chain ID | `84532` |
| GachaAuditDraw contract | `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281` |
| Pull ID | `0x32136aacd7e81a055f239b155ec5bb4573c4472c01575ee34f00d594a945b067` |
| Request transaction | `0xde39ee9f9ff2572970a2ffea51f6192c12525b4b6238608526fb3ff0bf00d365` |
| Request block | `70035790` |
| VRF request ID | `43842953928185989558007632620490644191197404393656698400004176007063696359088` |
| Fulfillment transaction | `0xdbd82b9f290765c49d3ec03a985597ba68aa75dbf0e9237a331263679642cbe2` |
| Fulfillment block | `70035801` |
| Random word | `18548086701671281845909981477542592940662529042367343027429996837769439303910` |
| Prize ID | `0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d` |
| Client-observed latency | `6,839 ms` |

Explorer links: [request transaction](https://sepolia.basescan.org/tx/0xde39ee9f9ff2572970a2ffea51f6192c12525b4b6238608526fb3ff0bf00d365), [fulfillment transaction](https://sepolia.basescan.org/tx/0xdbd82b9f290765c49d3ec03a985597ba68aa75dbf0e9237a331263679642cbe2), and [deployed contract](https://sepolia.basescan.org/address/0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281).

The timer starts immediately before `requestDraw` submission and stops when the first polling cycle observes `FULFILLED`; it includes request receipt waiting and polling delay and stops before the contract-preview re-verification call. It is one client-observed interval, not a mean or service-level guarantee.

### 2.2 Browser-based live draw

The browser-to-contract testnet draw is documented in [browser-vrf-testnet.md](evidence/browser-vrf-testnet.md).

| Field | Recorded value |
|---|---|
| Network | Base Sepolia |
| Chain ID | `84532` |
| GachaAuditDraw contract | `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281` |
| Pull ID | `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0` |
| Request transaction | `0x2a2ad50353427f55431791f4250e1234d49b01295d6ddbfc984c9712244f3d89` |
| Request block | `71215992` |
| VRF request ID | `113438118490252265108422715468827538188783276597324848735363252602894217401330` |
| Fulfillment transaction | `0x2987d67c6528912a9b14881454be8c226c78fe0954bdcdd2972d9e8a924ad68b` |
| Fulfillment block | `71216013` |
| Random word | `0x43e4a33374cfd01ea6e6788b1d2d910f2c77bbe8756f32c1181fbec238a17a35` |
| Prize ID | `0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d` |
| Contract audit status | `FULFILLED` |

Explorer links: [request transaction](https://sepolia.basescan.org/tx/0x2a2ad50353427f55431791f4250e1234d49b01295d6ddbfc984c9712244f3d89), [fulfillment transaction](https://sepolia.basescan.org/tx/0x2987d67c6528912a9b14881454be8c226c78fe0954bdcdd2972d9e8a924ad68b), and [contract](https://sepolia.basescan.org/address/0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281).

**Separation:** this browser draw used an injected EIP-1193 test wallet and a separately inserted Rp10,000 test-fixture balance. That balance was not credited by the BCA VA Sandbox settlement below.

## 3. Midtrans Sandbox payment record

The BCA VA Sandbox settlement evidence is documented in [midtrans-sandbox-settlement.md](evidence/midtrans-sandbox-settlement.md).

- Order ID: `GCH-20261213-PNDOPLD4`
- Method and amount: BCA Virtual Account, Rp10,000
- Result: `PENDING → SETTLED`
- Wallet credit: one `TOPUP_CREDIT` of Rp10,000
- Replay: two replays of the settlement webhook; no additional credit
- QRIS: settlement remained blocked by the Sandbox simulator

This is Sandbox evidence, not a real-money production transaction. The Sandbox settlement is not the funding source for the separate Base Sepolia draw in Section 2.

## 4. Other experiment records

| Evidence | Source |
|---|---|
| 10,000-vector deterministic prize distribution | [prize-mapping-distribution.md](evidence/prize-mapping-distribution.md) |
| 100-sample local mapping consistency check and one earlier Base Sepolia script observation | [VERIFICATION_EVIDENCE.md](VERIFICATION_EVIDENCE.md) |
| Repeated live VRF runner procedure; no completed batch at baseline freeze | [vrf-repeat-experiment-procedure.md](evidence/vrf-repeat-experiment-procedure.md) |
| Comparative local benchmark method and measurement boundaries | [comparative-benchmark-protocol.md](evidence/comparative-benchmark-protocol.md) |

## 5. Evidence still unavailable at baseline freeze

No archived screenshot set of the live BCA VA simulator, wallet ledger screen, or explorer transaction pages was included in the frozen repository snapshot. The transaction hashes and source evidence links above provide identifiers for independent lookup, but they should not be described as screenshots. Repeated live VRF draws, a live payment-to-draw series using the same settled funds, attributable Rupiah cost, physical ESP32 dispensing, and participant-based usability results were not available.
