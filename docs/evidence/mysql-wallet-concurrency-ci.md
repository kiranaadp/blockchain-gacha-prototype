# MySQL/InnoDB Wallet Concurrency Verification

**Verification date:** 14 December 2026  
**Repository branch:** `research/mysql-concurrency-tests`  
**Concurrency test commit:** `3baaa596a4cc377a0897a670d5d144eb3ad39c4e`  
**100-webhook replay test commit:** `b9341c7750f66cbe500e5748079ec09cd710ed9a`  
**GitHub Actions:** [Run #21 / 49205743384](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49205743384) (concurrency suite) and [Run #25 / 49211340840](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49211340840) (extended MySQL suite).  
**Result:** both MySQL test steps passed; Run #25 reported `OK (2 tests, 966 assertions)` for the dedicated MySQL suite.

## 1. Purpose

The existing Laravel PHPUnit suite uses SQLite in-memory. The separate integration suite described here executes the wallet reservation service against MySQL 8.4 with InnoDB and independent PHP worker processes, each using its own database connection. This provides a database-engine-specific check of the existing `WalletLedgerService::reserveForPull()` transaction and `lockForUpdate()` behavior.

The test does not change the production wallet implementation. It exercises the existing service.

## 2. Test environment

- MySQL service: `mysql:8.4`
- Storage engine checked by the suite: InnoDB
- Test configuration: `backend/phpunit.mysql.xml`
- Test class: `backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php`
- Worker: `backend/tests/Support/mysql-wallet-concurrency-worker.php`
- Each concurrent worker boots Laravel and opens its own MySQL connection before the start barrier is released.

## 3. Scenarios and asserted outcomes

| Scenario | Workload | Assertions passed |
|---|---|---|
| Normal reservation | One reservation of IDR 10,000 against IDR 10,000 | One ledger entry; available balance 0; reserved balance IDR 10,000. |
| Insufficient balance | 100 separate attempts of IDR 10,000 against IDR 5,000 | All 100 rejected; no ledger row; available balance unchanged; reserved balance remains 0. |
| Concurrent reservation with IDR 10,000 | 30 groups, 10 independent workers per group | In every group, one reservation succeeded and nine requests were rejected; no negative available balance; one reservation ledger row. |
| Concurrent reservation with IDR 50,000 | 30 groups, 10 independent workers per group | In every group, five reservations succeeded and five requests were rejected; available balance reached 0; reserved balance reached IDR 50,000; five ledger rows. |
| Concurrent duplicate request | 30 groups, 10 independent workers per group, same Pull ID and idempotency key within a group | All ten workers in each group received the same single ledger entry; one ledger row and one IDR 10,000 reservation per group. |
| Duplicate settlement webhook replay | 100 sequential HTTP POST replays through the Laravel webhook endpoint; Midtrans Status API response supplied by Http::fake; MySQL 8.4/InnoDB database | All 100 responses were HTTP 200; first response reported `already_processed = false`, remaining 99 reported `true`; wallet received exactly one IDR 10,000 TOPUP_CREDIT and one webhook event row. |

For the concurrent workloads, each group starts ten PHP workers after all ten have booted Laravel and opened separate MySQL connections. The requests are therefore not merely sequential calls in one test process.

## 4. CI result

Run #21 passed the original MySQL concurrency suite. Run #25 reran the dedicated MySQL suite after adding the duplicate-settlement webhook case; the MySQL job output was `OK (2 tests, 966 assertions)`. The same workflow also passed the SQLite PHPUnit suite (41 tests, 631 assertions), and its Playwright and other jobs completed successfully.


The MySQL/InnoDB test step in Run #21 completed successfully. The complete workflow also passed:

- Smart contracts job: success.
- IoT firmware and MQTT job: success.
- Backend job: success, including the existing SQLite PHPUnit suite, the MySQL/InnoDB integration suite, and Playwright browser tests.

The previous workflow attempt on the initial test commit failed at the test's engine-name assertion because the assertion compared a case-normalized engine string with a mixed-case expected value. The assertion was corrected to compare uppercase strings, and the subsequent Run #21 passed.

## 5. Evidence boundary

This result supports the wallet balance invariants for the tested reservation workloads on MySQL 8.4/InnoDB and the tested concurrency patterns. It does not prove correctness under every possible workload, deployment topology, isolation setting, deadlock pattern, or production load. It also does not establish end-to-end payment-to-draw integration, live VRF latency, production costs, or physical ESP32 dispensing.

The existing 41-test PHPUnit suite remains a separate SQLite in-memory suite. The MySQL result must be reported separately rather than being merged into the SQLite test count.
