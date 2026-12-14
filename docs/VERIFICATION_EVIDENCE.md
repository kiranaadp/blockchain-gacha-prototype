# Bukti Eksekusi Pengujian & Transaksi Testnet (Base Sepolia)

Dokumen ini mencatat output aktual seluruh pengujian otomatis, simulasi lokal, pengujian real TCP MQTT broker QoS 1, serta transaksi on-chain live **GachaAuditDraw + GachaTimelockController** di **Base Sepolia (Chain ID `84532`)** pada **11 Desember 2026**.

---

## 1. Smart Contract Test Suite (`contracts/`)

Perintah:
```bash
cd contracts
npx hardhat test
```

Ringkasan hasil aktual:
- **Total**: **20 passing** (`11 solidity`, `9 nodejs`), **0 failed**
- **Solidity Tests (`GachaAuditDraw.t.sol` & `Counter.t.sol`)**:
  - `test_TimelockPreventsImmediateConfigActivation()` — PASSED
  - `test_RequestDrawAndFulfillRandomWords()` — PASSED
  - `test_RejectsReplayPullIdAndMachineNonce()` — PASSED
  - `test_RejectsExpiredOrInvalidSignaturesOrPaused()` — PASSED
  - `test_RecordRefundAllowsOnlyOncePerTerminalPull()` — PASSED
  - `test_ConfigIsImmutableAfterProposal()` — PASSED
  - `test_CancelPendingDrawIgnoresLateVrfCallback()` — PASSED
  - `testFuzz_PrizeMappingMatchesCumulativeWeights(uint256)` (`256 runs`) — PASSED
  - `CounterTest` (`test_InitialValue`, `test_IncByZero`, `testFuzz_Inc(uint8)` `256 runs`) — PASSED
- **Node.js Tests (`node:test` + `viem`)**:
  - `Counter` (2 tests) — PASSED
  - `GachaAuditDraw` (2 tests) — PASSED
  - `GachaConfigVersioning` (3 tests) — PASSED
  - `GachaIgnitionAndVrfSetup` (1 test) — PASSED
  - `RelayerCliBridge` (1 test) — PASSED

---

## 2. Simulasi Teknis On-Chain & Config Versioning (`contracts/`)

### A. Verifikasi Config Versioning (`verify:config`)

Perintah:
```bash
npx hardhat run scripts/verify-config-versioning.ts
```

Output aktual (`hardhatOp`, Chain ID `31337`):
- `[Config v1]`: `proposeConfig` tx `0x3d0dfb3a820e36bfdcef9d32ecd6e92bbdbb9747a4c441b22ef92252d993945e` (`gasUsed=301287`), `activateConfig` tx `0x8d83780b9de7050bd7e4e12f23c8992818fe13b3d52436f26a411af49bbcbcaa` (`gasUsed=38745`), `hash match: true`
- `[Config v2]`: `hash match: true`, `activeVersion: 2n`
- `[Historical Re-verification]` (`randomWord=96`): `v1 -> PRIZE_SSR`, `v2 -> PRIZE_SECRET`

### B. Simulasi Duplikasi Refund & Re-verifikasi 100 Draw (`run-technical-tests-onchain.ts`)

Perintah:
```bash
npx hardhat run scripts/run-technical-tests-onchain.ts
```

Output JSON aktual (mencakup re-verifikasi kontrak Base Sepolia terbaru ber-Timelock):
```json
{
  "test_3_duplicate_refund_onchain": {
    "duplicate_attempts": 30,
    "reverted_attempts": 30,
    "refund_recorded_events": 1,
    "passed": true
  },
  "test_6_draw_reverification_local": {
    "samples": 100,
    "matched": 100,
    "match_rate_pct": 100,
    "request_gas_median": 411367,
    "request_gas_p95": 411379,
    "fulfill_gas_median": 128253,
    "fulfill_gas_p95": 129125,
    "passed": true
  },
  "test_6_live_base_sepolia_reverification": {
    "contract": "0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281",
    "pull_id": "0x32136aacd7e81a055f239b155ec5bb4573c4472c01575ee34f00d594a945b067",
    "config_version": 1,
    "config_hash_match": true,
    "prize_match": true,
    "random_word": "18548086701671281845909981477542592940662529042367343027429996837769439303910",
    "prize_id": "0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d"
  }
}
```

---

## 3. Backend Laravel & Real TCP MQTT QoS 1 Broker Tests

### A. Suite PHPUnit Lengkap (`backend/`)

Perintah:
```bash
cd backend
php vendor/bin/phpunit --testdox
```

Output aktual (`PHP 8.4.27`, `PHPUnit 12.5.48`, `sqlite :memory:`):
- **Total**: **OK (`24 tests`, `409 assertions`)**, durasi `39.323s`
- `ApiDatabaseIntegration` (2 tests, termasuk challenge signer acak + expiry via `/api/v1/me/signers/challenge`) — PASSED
- `BlockchainRelayer` (4 tests, termasuk penolakan `CHALLENGE_REPLAYED`, `CHALLENGE_EXPIRED`, `SIGNATURE_INVALID`, auto-cancel VRF timeout, dan auto-reclaim lease `PROCESSING` pada outbox) — PASSED
- `Esp32MqttIntegration` (7 tests, termasuk broker TCP Aedes QoS 1, rekonsiliasi operator API/CLI, dan atomic claim + auto-reclaim lease `PROCESSING` pada `outbox:dispatch-mqtt`) — PASSED
- `MidtransIntegration` (8 tests, termasuk reservasi atomik `CREATING`, rekonsiliasi `/v2/{order_id}/status` saat charge ambigu, dan preservasi `UNKNOWN_PROVIDER_STATE`) — PASSED
- `PullApi` (1 test) — PASSED
- `Example` (2 tests) — PASSED

### B. Verifikasi Live Midtrans Sandbox API (`MidtransService`)

Selain skenario `Http::fake()` di PHPUnit (termasuk replay webhook 35x), `MidtransService::chargeTopup` dan `getTransactionStatus` telah diuji langsung terhadap `https://api.sandbox.midtrans.com` dengan kredensial sandbox:
- **Order ID**: `GCH-SBX-20261210191956-8b5b32` (`bank_transfer` BCA VA `Rp10.000`)
- **`POST /v2/charge`**: `status_code = "201"`, `transaction_id = "079270eb-adc8-4288-b534-be8f700e7532"`, `transaction_status = "pending"`, `va_numbers_count = 1`
- **`GET /v2/{order_id}/status`**: `status_code = "201"`, `transaction_status = "pending"`
- *Catatan*: Webhook settlement otomatis sesudah pembayaran manual di Simulator Midtrans Sandbox UI belum dipicu langsung dari Sandbox ke localhost; pemrosesan webhook SHA-512 + verifikasi status + idempotensi 35x diuji di PHPUnit dengan `Http::fake()`.

### C. Pengujian Real TCP MQTT Broker QoS 1 (`iot/mqtt-e2e/`)

Selain tes mock/unit, harness broker TCP Aedes (`iot/mqtt-e2e/qos1-broker-harness.mjs`) menjalankan pertukaran paket MQTT 3.1.1 QoS 1 nyata (`PUBLISH` + `PUBACK` + persistent session `clean = false`):
- **Integrasi dengan Laravel `PhpMqttPublisher` & `PhpMqtt\Client\MqttClient`** (`Esp32MqttIntegrationTest`): mempublikasikan `cmd/dispense` (`qos=1`), menerima `telemetry/dispense` (`ACTUATING` & `DISPENSED`, `qos=1`), memverifikasi `pubacks >= 3`, dan menyelesaikan settlement saldo 1x di database.
- **Self-test offline queue (`node qos1-broker-harness.mjs --self-test`)**:
  ```json
  {
    "passed": true,
    "offline_persistent_session_redelivery": true,
    "total_pubacks": 7,
    "qos1_message_count": 8,
    "all_wire_qos": [1]
  }
  ```

---

## 4. Bukti Deployment & Transaksi Live Base Sepolia (`84532`) — Versi Timelock

### A. Deployment Ignition (`chain-84532-timelock`)

- **GachaAuditDraw**: `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281` ([BaseScan](https://sepolia.basescan.org/address/0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281))
  - Deploy Tx: `0x091778f49639c6752881c11c32b872809e32c34f450445fb17c3ab3f2ee75f93` (Block `70032064`, [BaseScan](https://sepolia.basescan.org/tx/0x091778f49639c6752881c11c32b872809e32c34f450445fb17c3ab3f2ee75f93))
- **GachaTimelockController** (`minDelay = 300s`): `0xba4Fe032A919a96da00868f9d3e5c0789d34e759` ([BaseScan](https://sepolia.basescan.org/address/0xba4Fe032A919a96da00868f9d3e5c0789d34e759))
  - Deploy Tx: `0xf43cd90d333643c5d1f1e1e153a128e677fbd8fc1550f1361b267de90ad4ee79` (Block `70032075`, [BaseScan](https://sepolia.basescan.org/tx/0xf43cd90d333643c5d1f1e1e153a128e677fbd8fc1550f1361b267de90ad4ee79))
- **Governance Handover ke Timelock**:
  - `grantConfigExecutorToTimelock`: `0x50bb8fa47b5a0d3182c843ff6574f62052e3b2f5c552a5553ebe11254641e111` (Block `70032104`)
  - `grantDefaultAdminToTimelock`: `0x799e2a41bd5e5517ed92287292f9ae72fde4ad01026cfc6b8fadd97026fb2fa7` (Block `70032126`)
  - `renounceDeployerDefaultAdmin`: `0xcc4f6d5860dfdb17d88991992f3945a5ad8d74283ac272340d9b4c2b3b7564db` (Block `70032148`)

### B. Chainlink VRF v2.5 & Eksekusi Timelock Setup (`testnet-vrf-setup.ts`)

- **Subscription ID**: `104711352466769628793423681065378748054178615112608103902429450390189079324235`
- **Add VRF Consumer Tx**: `0x9c47003cc0d247cbae8b707bf9e454992283f9773ec7b272ba786ba11832acff`
- **Timelock `scheduleBatch` (Roles) Tx**: `0x4ca8a019be80417574e3a3e72697aeb5c08a9f4c442b4e5b59b19321dc6a55a8`
- **Timelock `executeBatch` (Roles, setelah 300s) Tx**: `0x328c2134b85de13339a11838bde0b714d06531bc26c9e51ff49645c4faf7a95d`
- **Register Machine (`GACHA-001`) Tx**: `0xa7d22b207b7f897463dc4195bda46b030499a9c769a72568dfc4cd5879a6992c`
- **Propose Config v1 Tx**: `0x3cc7c90c6e04d8712663381a5d4502cc70e99db7339c9f51e630e0f6592348a4`
- **Verifikasi Timelock**: Pemanggilan langsung `activateConfig(1)` oleh deployer terbukti **revert** sebelum melalui Timelock.
- **Timelock `schedule(activateConfig v1)` Tx**: `0x68f290df89cbb11642f7bdbd11c11969c908f0f4a53dd768588c2a4bf5ab3e5c`
- **Timelock `execute(activateConfig v1, setelah 300s)` Tx**: `0xb1b0357fdcbc7776d047014e820841839771c48a7215328c6c1a63d0245b7cb9`

### C. Eksekusi Live Chainlink VRF v2.5 Draw (`testnet-vrf-draw.ts`)

- **Pull ID**: `0x32136aacd7e81a055f239b155ec5bb4573c4472c01575ee34f00d594a945b067`
- **Request Tx Hash**: `0xde39ee9f9ff2572970a2ffea51f6192c12525b4b6238608526fb3ff0bf00d365` (Block `70035790`, `gasUsed = 337710`, [BaseScan](https://sepolia.basescan.org/tx/0xde39ee9f9ff2572970a2ffea51f6192c12525b4b6238608526fb3ff0bf00d365))
- **VRF Request ID**: `43842953928185989558007632620490644191197404393656698400004176007063696359088`
- **Fulfill Tx Hash**: `0xdbd82b9f290765c49d3ec03a985597ba68aa75dbf0e9237a331263679642cbe2` (Block `70035801`, [BaseScan](https://sepolia.basescan.org/tx/0xdbd82b9f290765c49d3ec03a985597ba68aa75dbf0e9237a331263679642cbe2))
- **Random Word**: `18548086701671281845909981477542592940662529042367343027429996837769439303910`
- **Prize ID**: `0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d`
- **Re-verify Match**: `true`, **Latency**: `6839 ms`

*(Deployment awal pra-Timelock `0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8` memiliki pull audit `0x700feaa49cef6400362ea3b9fc6a0877d71ec493166b66c5901d462fa7cd101c` pada tx `0x76524d9660b84dab6b494a8008de0c0ed38c34d306284143222796bbbb6c03b9` / fulfill `0x8e3387ead2199f2cae8f1c6284948d77442e04a99b6aa19407538a85655e85f9`.)*

---

## 5. Penyelarasan Klaim Implementasi & Batasan Pengujian

1. **Governance Smart Contract (Timelock tanpa Multisig M-of-N)**: Kontrak menerapkan **role-based governance (`AccessControl`) dengan `GachaTimelockController`** (`minDelay = 300s`). Pada deployment Base Sepolia saat ini, parameter `governanceProposer` dan `governanceExecutor` menggunakan alamat EOA deployer (bukan kontrak multisig M-of-N).
2. **Deduplikasi `dispense_id` ESP32**: [DispenseStateMachine.h](../iot/esp32_gacha/lib/DispenseStateMachine/DispenseStateMachine.h) menyimpan `last_dispense_id` serta ring-buffer riwayat persisten di NVS dengan kapasitas **32 `dispense_id` terminal terakhir** (`kHistoryCapacity = 32`).
3. **Rekonsiliasi Operator**: Alur operator tersedia melalui [OperatorDispenseController.php](../backend/app/Http/Controllers/Api/V1/OperatorDispenseController.php) (`GET /api/v1/operator/dispense-jobs`, `POST /api/v1/operator/dispense-jobs/{dispense_id}/reconcile` dengan middleware `EnsureOperator`) dan perintah Artisan `dispense:reconcile`.
4. **Keamanan & Otomatisasi Tambahan**:
   - Outbox worker (`outbox:dispatch-mqtt` & `outbox:process-chain`) mengklaim baris secara atomik (`PENDING -> PROCESSING`) dan otomatis memulihkan lease `PROCESSING` yang kedaluwarsa (`OutboxMessage::reclaimStaleProcessing`, default 120 detik) apabila worker mati.
   - Worker `chain:sync-draws` otomatis membatalkan permintaan VRF yang melewati batas `minCancelDelay` melalui `cancelPendingDraw()` dan memicu refund off-chain + pencatatan `RECORD_REFUND_ONCHAIN`.
   - Penautan signer (`POST /api/v1/me/signers`) mensyaratkan challenge persisten ber-`nonce` acak, kedaluwarsa (`expires_at` 5 menit), single-use (`consumed_at`), dan tanda tangan kriptografis EIP-191.
   - Kegagalan komunikasi ambigu pada Midtrans `/v2/charge` (timeout/5xx) otomatis diperiksa ulang via `/v2/{order_id}/status` atau dipertahankan dalam status `UNKNOWN_PROVIDER_STATE` agar tidak terjadi duplikasi charge maupun order yatim.
   - Firmware ESP32 mendukung transport TLS (`WiFiClientSecure` + `MQTT_CA_CERT` saat `MQTT_USE_TLS = true`).
   - CI otomatis tersedia melalui `.github/workflows/ci.yml` (Hardhat test/typecheck, Laravel PHPUnit + broker TCP Aedes, serta PlatformIO build `pio run` — Run `#48630071768` selesai `success` pada seluruh 3 job).
5. **Perangkat Fisik, Settlement Sandbox & Antarmuka Pengguna**: Host Windows ini belum memiliki `pio` (PlatformIO CLI) atau board ESP32 fisik terpasang sehingga build firmware lokal & uji aktuator/IR fisik belum dijalankan di host ini (build `pio run` dikonfigurasi di GitHub Actions CI). Transaksi live Midtrans Sandbox (`GCH-SBX-20261210191956-8b5b32`) sudah lolos `charge` dan `status` API (`201 pending`), sedangkan settlement akhir di simulator web Midtrans + aplikasi UI frontend (mockup naskah) tetap di luar cakupan eksekusi host lokal.

---

## 6. Automated Browser E2E & Negative Transaction Verification

### A. Ringkasan Eksekusi CI & Pengujian Terkini
- **Run #17 — Baseline Implementasi (Phase 3.3.4)**:
  - **Commit**: `7297b420143c19e7216719086e785dbb6c7ee24b` (`Phase 3.3.4: harden Midtrans webhook signature key precedence and validate CI`)
  - **Workflow**: [`49112795070`](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49112795070) (`completed — success`, `3/3 jobs SUCCESS`)
  - **Artifact**: `playwright-e2e-artifacts` (Artifact ID `16675464034`, `704.787 bytes`)
- **Run #18 — Validasi Dokumentasi (Phase 3.3.5)**:
  - **Commit**: `97d9db42963e2b99f8f5e0a75c8bebd71904762e` (`Phase 3.3.5: synchronize final verification evidence and audit documentation`)
  - **Workflow**: [`49113941933`](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49113941933) (`completed — success`, `3/3 jobs SUCCESS`)
  - **Artifact**: `playwright-e2e-artifacts` (Artifact ID `16675439782`, `702.564 bytes`)
  - **Catatan**: Run #18 memvalidasi repository setelah perubahan dokumentasi Phase 3.3.5 dan bukan pengujian langsung eksperimen manual Midtrans maupun VRF.
- **Rincian Job pada Run #17 & Run #18**:
  - `Smart Contracts (Hardhat 3 + TypeScript)`: `completed — success` (`20 passing: 11 solidity, 9 nodejs`)
  - `Backend Laravel + Real TCP MQTT Broker`: `completed — success` (Vite production build + PHPUnit `41 tests, 631 assertions` + Playwright Browser E2E `4 passed` + artifact upload `playwright-e2e-artifacts`)
  - `IoT ESP32 Firmware Build (PlatformIO) & MQTT QoS 1 Self-Test`: `completed — success` (`pio run` `[SUCCESS]` & `qos1-broker-harness.mjs --self-test` `passed: true`, `qos1_message_count: 8`)
  - *(Artifact Playwright berisi screenshot halaman pemain dan `test-results` dari Playwright, bukan bukti settlement Midtrans, transaksi blockchain, maupun pengujian perangkat fisik.)*

### B. Pemisahan Jenis Pengujian & Status Komponen

| Komponen | Status | Cakupan & Catatan Bukti |
| :--- | :--- | :--- |
| **Smart Contract automated tests** | **PASS** | `20 passing` (`11 solidity`, `9 nodejs`) pada CI Run #17 — termasuk Timelock 300s, fuzz prize mapping, dan kompatibilitas dual-signature `relayer-cli.mjs`. |
| **Backend automated tests (PHPUnit)** | **PASS** | `41 tests, 631 assertions` pada CI Run #17 — termasuk matriks 10 skenario prioritas `MIDTRANS_SIGNATURE_SECRET_KEY`, `MIDTRANS_ALLOW_SERVER_KEY_WEBHOOK_FALLBACK=false`, replay 35×, dan wallet ledger. |
| **Playwright tests (`kapsulchain.spec.mjs`)** | **PASS** | `4 passed` pada CI Run #17 (Chromium headless `390×844`, `360×800`, `1280×800`, termasuk negative nonce & EIP-712 cancellation). |
| **MQTT QoS 1 self-test** | **PASS** | `qos1-broker-harness.mjs --self-test` (`passed: true`, `qos1_message_count: 8`) pada CI Run #17. |
| **PlatformIO firmware build** | **PASS** | `pio run` (`[SUCCESS]`) pada CI Run #17 (bukan pengujian perangkat fisik). |
| **Midtrans BCA VA Sandbox settlement** | **COMPLETED** | Order `GCH-20261213-PNDOPLD4` (`Rp10.000`) terverifikasi `SETTLED` via simulator resmi + webhook HTTPS, `TOPUP_CREDIT` 1×, replay 2× aman (detail di Bagian 7). |
| **Midtrans QRIS Sandbox settlement** | **BLOCKED** | Charge `201 pending` & webhook `pending`/`expire` berhasil, tetapi simulator QRIS Midtrans mengembalikan `"Transaction is unsuccessful."` (detail di Bagian 7). |
| **Browser-to-Base-Sepolia VRF experiment** | **COMPLETED — DOCUMENTED EVIDENCE** | Pull ID `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0` terverifikasi `FULFILLED` menggunakan *injected EIP-1193 test wallet* dan saldo *test fixture* terpisah dari eksperimen BCA VA (detail di Bagian 8; bukti terdokumentasi di repository, bukan verifikasi independen via explorer). |
| **Physical ESP32 dispensing** | **NOT TESTED** | Setelah VRF `FULFILLED`, `dispense_job` tetap berstatus `PREPARED` dengan `reserved_balance = Rp10.000`; aktuator motor dan sensor IR fisik belum diuji. |
| **Usability evaluation with participants** | **NOT TESTED** | Belum ada evaluasi usability dengan peserta (tidak ada nilai SUS, jumlah responden, maupun wawancara; ditetapkan sebagai *future work*). |

### C. Verifikasi Negatif Transaksi & Validasi Machine Nonce (Database-Verified di SQLite Terisolasi)
`PullController::prepare()` membedakan empat kondisi kegagalan nonce secara teknis:
- **Malformed nonce**: Dibuktikan melalui Laravel request validation (`regex:/^0x[0-9a-fA-F]{64}$/`) → ditolak **HTTP `422`** sebelum menyentuh tabel `machine_sessions` atau `pulls`.
- **Unregistered nonce**: Dibuktikan melalui pencarian `nonce_hash` (`sha256`) pada `machine_sessions` yang tidak menghasilkan baris → ditolak **HTTP `409` (`NONCE_USED_OR_EXPIRED`)**.
- **Used nonce**: Dibuktikan melalui kondisi status session (`status !== 'ISSUED'`, yaitu `CLAIMED`) → ditolak **HTTP `409` (`NONCE_USED_OR_EXPIRED`)**.
- **Expired nonce**: Dibuktikan melalui pemeriksaan `expires_at->isPast()` pada session valid yang benar-benar terdaftar (`status` tetap `ISSUED`) → ditolak **HTTP `409` (`NONCE_USED_OR_EXPIRED`)**.

Hasil pengujian otomatis pada Scenario 5 (`backend/tests/e2e/kapsulchain.spec.mjs`) dengan allowlist error listener ketat per-request `(method, urlPattern, status)` terhadap SQLite terisolasi (`backend/database/playwright.sqlite`):

| Test Case | HTTP Response | Kondisi Machine Session | Hasil |
| :--- | :--- | :--- | :--- |
| Malformed nonce | `422` | Tidak mencapai pemeriksaan session | **PASS** |
| Unregistered nonce | `409` | Session tidak ditemukan | **PASS** |
| Used nonce | `409` | Status `CLAIMED` | **PASS** |
| Expired nonce | `409` | `ISSUED`, tetapi `expires_at` lampau | **PASS** |
| EIP-712 cancellation | Tidak ada `confirm` | Pull tetap `PREPARED` | **PASS** |

Untuk seluruh empat skenario nonce di atas, verifikasi SQLite memastikan `available_balance = 50000` (tidak berubah), `reserved_balance = 0`, tidak ada Pull baru yang tidak sah, `PULL_RESERVE = 0`, dan `SUBMIT_DRAW_ONCHAIN = 0`. Untuk pembatalan EIP-712 (`code: 4001`), Pull tercatat sebagai `PREPARED`, tetapi saldo belum direservasi (`available_balance = 50000`, `reserved_balance = 0`, `PULL_RESERVE = 0`, `SUBMIT_DRAW_ONCHAIN = 0`) dan proses `confirm` belum dilakukan (status `PREPARED` **bukan** transaksi draw yang berhasil).

---

## 7. Live Midtrans Sandbox Settlement Verification

- **Status**: **COMPLETED** untuk **BCA Virtual Account** (`GCH-20261213-PNDOPLD4`); **BLOCKED** untuk **QRIS** (Simulator QRIS Midtrans mengembalikan `"Transaction is unsuccessful."`).
- **Bukti Settlement Live BCA VA (`GCH-20261213-PNDOPLD4`)**:
  - **Metode & Nominal**: `va` (`bca`), `Rp10.000` (`currency = IDR`).
  - **Charge**: `201 pending` via UI `/wallet`.
  - **Settlement & Webhook**: Diselesaikan via simulator resmi BCA VA (`simulator.sandbox.midtrans.com/bca/va/index`), webhook `settlement` diterima melalui HTTPS tunnel sementara ke `POST /api/v1/webhooks/midtrans` (`PaymentWebhookEvent` ID `4`: `signature_valid = true`, `status_api_verified = true`, `processing_status = PROCESSED`, `processed_at = 2026-12-13T11:55:26Z`).
  - **Order & Wallet Credit**: `PaymentOrder.local_status` berubah `PENDING` → **`SETTLED`** (`provider_status = settlement`); `WalletLedger` mencatat tepat `1` entri `TOPUP_CREDIT` (`idempotency_key: topup:GCH-20261213-PNDOPLD4`); saldo `Wallet` (`id = 9`) bertambah **`Rp0` → `Rp10.000`**.
  - **Duplicate Webhook Replay**: 2× replay payload settlement asli mengembalikan HTTP `200` (`already_processed = true`), saldo tetap `Rp10.000`, dan `TOPUP_CREDIT` tetap `1`.
- **Midtrans Signature Verification Hardening (Phase 3.3.4)**:
  1. `MIDTRANS_SIGNATURE_SECRET_KEY` merupakan credential utama untuk validasi webhook (`SHA512(order_id + status_code + gross_amount + key)`).
  2. Ketika `MIDTRANS_SIGNATURE_SECRET_KEY` terkonfigurasi, `MIDTRANS_WEBHOOK_SERVER_KEY` dan `MIDTRANS_SERVER_KEY` ditolak (`HTTP 403`).
  3. `MIDTRANS_WEBHOOK_SERVER_KEY` hanya dipakai sebagai *deprecated legacy fallback* apabila `MIDTRANS_SIGNATURE_SECRET_KEY` kosong.
  4. `MIDTRANS_SERVER_KEY` hanya dipakai sebagai fallback webhook apabila kedua kunci di atas kosong dan `MIDTRANS_ALLOW_SERVER_KEY_WEBHOOK_FALLBACK=true` (default `false`).
  5. `MIDTRANS_SERVER_KEY` tetap digunakan untuk autentikasi Core API Midtrans (`POST /v2/charge`, `GET /v2/{order_id}/status`).
- **Detail Lengkap**: Lihat [docs/evidence/midtrans-sandbox-settlement.md](./evidence/midtrans-sandbox-settlement.md).

---

## 8. Browser-to-Blockchain Live VRF Verification

- **Status**: **COMPLETED — DOCUMENTED EVIDENCE** (Browser Chromium + *injected EIP-1193 secp256k1 test wallet*, bukan interaksi GUI MetaMask → Laravel MySQL → Relayer → Base Sepolia `GachaAuditDraw` → Chainlink VRF v2.5 → Public Audit)
- **Bukti Eksekusi Live (13 Desember 2026)**:
  - **Contract & Network**: Base Sepolia (`84532`), `GachaAuditDraw` `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281`, `activeConfigVersion = 1`.
  - **Pull ID**: `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0`
  - **Player Signer**: `0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266` (linked via EIP-191 `personal_sign`, pull authorized via EIP-712 `eth_signTypedData_v4`).
  - **Request Tx Hash**: `0x2a2ad50353427f55431791f4250e1234d49b01295d6ddbfc984c9712244f3d89` (block `71215992`).
  - **VRF Request ID**: `113438118490252265108422715468827538188783276597324848735363252602894217401330`.
  - **Fulfillment Tx Hash**: `0x2987d67c6528912a9b14881454be8c226c78fe0954bdcdd2972d9e8a924ad68b` (block `71216013`).
  - **Random Word & Prize ID**: `0x43e4a33374cfd01ea6e6788b1d2d910f2c77bbe8756f32c1181fbec238a17a35` / `0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d`.
  - **Public Audit & On-Chain Cross-Check**: `/verify?pullId=...` (tanpa login) dan `GET /api/v1/pulls/{pull_id}/audit` (`HTTP 200`) cocok 100% dengan `getDraw(pullId)` pada Base Sepolia (`status = 2`, `FULFILLED`).
- **Pemisahan Status & Batasan**: Penandatanganan browser menggunakan *injected EIP-1193 provider* berbasis kunci uji secp256k1 dan saldo test fixture `Rp10.000`; `dispense_job.status` tetap `PREPARED` (`reserved_balance = 10000`). Pengujian board ESP32 fisik, motor aktuator, sensor IR (`DISPENSED`), serta usability evaluation tetap berstatus `NOT TESTED`. Detail lengkap tersedia pada [docs/evidence/browser-vrf-testnet.md](./evidence/browser-vrf-testnet.md).

---

## Research Baseline Freeze

Bagian ini membekukan kondisi repository sebagai dasar revisi naskah paper penelitian KapsulChain.

### A. Repository Reference
- **Repository URL**: `https://github.com/kiranaadp/blockchain-gacha-prototype.git`
- **Branch Utama**: `main`
- **Baseline Implementasi & CI**: Commit [`7297b420143c19e7216719086e785dbb6c7ee24b`](https://github.com/kiranaadp/blockchain-gacha-prototype/commit/7297b420143c19e7216719086e785dbb6c7ee24b) (Phase 3.3.4)
- **Baseline Dokumentasi Phase 3.3.5**: Commit [`97d9db42963e2b99f8f5e0a75c8bebd71904762e`](https://github.com/kiranaadp/blockchain-gacha-prototype/commit/97d9db42963e2b99f8f5e0a75c8bebd71904762e)
- **Tanggal Baseline**: 13 Desember 2026

### B. Verified Automated CI
- **Run #17 (Validasi Implementasi Phase 3.3.4)**: [`49112795070`](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49112795070) (`completed — success`, `3/3 jobs SUCCESS`, artifact `16675464034`, `704.787 bytes`).
- **Run #18 (Validasi Dokumentasi Phase 3.3.5)**: [`49113941933`](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49113941933) (`completed — success`, `3/3 jobs SUCCESS`, artifact `16675439782`, `702.564 bytes`).
- **Hasil Seluruh Job**:
  - Smart Contracts (`hardhat test`): `20 passing` (`11 solidity`, `9 nodejs`) + Hardhat build & TypeScript typecheck.
  - Backend Laravel (`phpunit`): `41 tests, 631 assertions` + Vite production build.
  - Playwright Browser E2E (`npm run test:e2e`): `4 passed`.
  - PlatformIO Firmware Build (`pio run`): `[SUCCESS]`.
  - MQTT QoS 1 Self-Test (`qos1-broker-harness.mjs --self-test`): `passed: true`, `qos1_message_count: 8`.

### C. Manual Experiment Evidence
- **Midtrans BCA VA Sandbox**: **COMPLETED** (`GCH-20261213-PNDOPLD4`, `Rp10.000`, Sandbox bukan uang sungguhan; `PENDING` → `SETTLED`, 1× `TOPUP_CREDIT`, 2× replay aman).
- **Midtrans QRIS Sandbox**: **BLOCKED** (charge & webhook `pending`/`expire` berhasil, namun simulator QRIS Midtrans mengembalikan `"Transaction is unsuccessful."`).
- **Browser-to-Base-Sepolia VRF**: **COMPLETED — DOCUMENTED EVIDENCE** (`Pull ID: 0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0`, Chainlink VRF v2.5 di Base Sepolia Chain ID `84532`, `FULFILLED`, menggunakan *injected EIP-1193 test wallet* dan saldo *test fixture* `Rp10.000`).

### D. Research Limitations
- **Physical ESP32 Dispensing**: **`NOT TESTED`** (`draw_status = FULFILLED`, `dispense_job.status = PREPARED`, `reserved_balance = Rp10.000`; ESP32 fisik, aktuator motor, dan sensor IR belum diuji).
- **Usability Evaluation**: **`NOT TESTED`** (belum ada responden, nilai SUS, kuesioner, maupun wawancara; dicatat sebagai *future work*).
- **End-to-End Payment-to-Draw Integration**: Belum dibuktikan sebagai satu rangkaian terintegrasi dari settlement pembayaran Midtrans menuju eksekusi VRF pada akun dan transaksi yang sama.

### E. Research Scope
Evidence pada baseline ini mendukung:
- Implementasi prototipe sistem gacha hybrid (Laravel 13 + MySQL ledger + Smart Contract + ESP32 firmware).
- Transparansi catatan undian dan *traceability* menggunakan Pull ID (66 karakter) dari aplikasi pemain hingga catatan audit.
- Verifikasi catatan melalui endpoint & halaman **Public Audit** (`/verify`, `GET /api/v1/pulls/{pull_id}/audit`) untuk memitigasi risiko operator menyembunyikan atau memanipulasi hasil (Threat T5).
- Penggunaan **EIP-712 Dual-Signature Authorization** (pemain + backend) sebelum pengiriman transaksi on-chain.
- Pengacakan dan pemenuhan draw menggunakan **Chainlink VRF v2.5** pada jaringan **Base Sepolia**.
- Keamanan settlement dan *idempotency* webhook **Midtrans** (berbasis `MIDTRANS_SIGNATURE_SECRET_KEY` dengan prioritas ketat, evidence Sandbox BCA VA, serta automated tests).

Baseline ini **tidak** mengklaim keberhasilan pengeluaran kapsul fisik maupun efektivitas usability karena kedua aspek tersebut belum diuji.


---

## 9. MySQL/InnoDB Wallet Concurrency Verification

A dedicated MySQL integration suite was added separately from the existing SQLite in-memory PHPUnit suite. It runs against MySQL 8.4 with InnoDB and uses independent PHP worker processes with separate database connections.

- **Test class**: `backend/tests/Integration/MySql/WalletLedgerConcurrencyTest.php`
- **Worker**: `backend/tests/Support/mysql-wallet-concurrency-worker.php`
- **Configuration**: `backend/phpunit.mysql.xml`
- **CI Run #21**: [49205743384](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49205743384) — **SUCCESS**, 3/3 workflow jobs passed.
- **Detailed evidence**: [mysql-wallet-concurrency-ci.md](evidence/mysql-wallet-concurrency-ci.md).

### Scenarios verified

1. A normal IDR 10,000 reservation against an IDR 10,000 balance creates one reservation ledger entry.
2. One hundred separate IDR 10,000 reservation attempts against an IDR 5,000 balance are rejected without changing the balance or creating ledger entries.
3. Thirty groups of ten concurrent workers compete for an IDR 10,000 balance. Each group produces one successful reservation and nine insufficient-balance rejections.
4. Thirty groups of ten concurrent workers compete for an IDR 50,000 balance. Each group produces five successful reservations and five insufficient-balance rejections.
5. Thirty groups of ten concurrent retries use the same Pull ID and idempotency key within each group. Each group returns one shared ledger entry and creates only one reservation.

The suite verifies the tested balance invariants under MySQL/InnoDB concurrency. It does not establish correctness for every deployment, isolation, deadlock, or production-load condition. The original PHPUnit suite remains separate and continues to use SQLite in-memory.


---

## 9. Addendum: Extended MySQL and Prize-Mapping Verification (14 December 2026)

### A. MySQL 8.4/InnoDB extended suite

GitHub Actions [Run #25](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49211340840) completed successfully in all three jobs. The dedicated MySQL 8.4/InnoDB suite reported **2 tests, 966 assertions, all passing**. It includes the existing 30-group concurrent wallet reservation scenarios and a new 100-replay synthetic settlement webhook test.

The webhook replay test sends the same signed settlement payload 100 times to the Laravel webhook endpoint. The provider Status API response is supplied by Laravel Http::fake while the actual database operations run against MySQL/InnoDB. All 100 endpoint responses return HTTP 200; the first reports `already_processed = false`, the remaining 99 report `true`; the wallet receives one IDR 10,000 TOPUP_CREDIT and one webhook event row. This is a MySQL-backed application integration test, not 100 live Midtrans transactions or 100 provider-originated webhook deliveries.

Full test details are recorded in [mysql-wallet-concurrency-ci.md](evidence/mysql-wallet-concurrency-ci.md).

### B. Deterministic 10,000-vector prize-mapping distribution check

The script `contracts/scripts/evaluate-prize-distribution.mjs` was executed in the Smart Contracts CI job. For local reference weights 50/30/15/5, observed counts were 4,990, 3,071, 1,441, and 498. The goodness-of-fit result was `chi-square = 4.029`, `df = 3`, and approximate `p = 0.25834963` at `alpha = 0.05`.

The words were generated deterministically from SHA-256 test labels. They are not Chainlink VRF samples. The non-significant result does not prove fairness, unpredictability, or cryptographic security, and the local v2 reference configuration is not asserted to be the currently active Base Sepolia configuration. The complete method and interpretation are documented in [prize-mapping-distribution.md](evidence/prize-mapping-distribution.md).

### C. Repeatable live VRF runner

A batch runner has been added at `contracts/scripts/testnet-vrf-batch.ts`, invoked with `npm run vrf:batch`. It defaults to 30 sequential Base Sepolia draws and records Pull IDs, request/fulfillment transaction data, latency, prize re-verification, and Chainlink subscription LINK/native balance deltas. It has not yet been executed. It requires the authorized relayer key, contract address, subscription ID, and sufficient testnet subscription funding. It does not integrate Midtrans payment or debit a Laravel wallet. See [vrf-repeat-experiment-procedure.md](evidence/vrf-repeat-experiment-procedure.md).

### D. Remaining boundaries

Repeated live VRF measurements, integrated payment-to-draw using the same settled payment balance, production cost measurement, empirical baseline benchmarking, participant-based usability evaluation, successful QRIS settlement, and physical ESP32 testing remain unverified. Do not describe these as completed results.


## 10. Addendum: Integrated Payment-to-Pull Test and Prepared Evaluation Protocols (14 December 2026)

### A. MySQL payment-to-pull application integration test

A dedicated MySQL test now exercises the same database wallet through this sequence: create a BCA VA top-up order; process a signed settlement webhook with the Midtrans Status API response mocked; verify the settlement credits the wallet; issue a machine session; prepare a pull; confirm the pull; and verify the exact same wallet moves IDR 10,000 from available to reserved balance and writes the draw-submission outbox record.

The test uses the Laravel application routes and real MySQL/InnoDB persistence, but mocks Midtrans network responses and the blockchain relayer. It therefore validates the application/database handoff from a simulated settlement to a reserved pull. It is not a live Midtrans payment and does not submit a live Base Sepolia requestDraw/VRF transaction. **CI Run #46 passed this test** as part of the MySQL suite (3 tests, 983 assertions).

### B. Active deployed prize configuration mapping test

A new script, `contracts/scripts/evaluate-active-config-mapping.ts`, reads the active configuration directly from the Base Sepolia contract and applies 10,000 deterministic SHA-256 test vectors to those exact on-chain weights and prize IDs. It records active config version/hash and per-prize counts. Run with `GACHA_CONTRACT_ADDRESS=... MAPPING_SAMPLES=10000 npm run mapping:active` from `contracts/`.

This is a mapping consistency check against the deployed configuration; it is not Chainlink VRF sampling, not a live draw, and not proof of fairness or unpredictability. It requires RPC access and a deployed contract address but no funded relayer or VRF subscription.

### C. VRF fee and cost analysis

The repeated-VRF runner records request and fulfillment Base receipt `l1Fee` values when exposed by the RPC receipt, captures the coordinator `RandomWordsFulfilled` event (request ID, subscription ID, `payment`, `nativePayment`, and `success`), and checks that the on-chain prize ID matches the contract preview. A conversion utility is available as `npm run vrf:cost -- vrf-batch-results.json`. It requires operator-supplied `ETH_IDR`, `LINK_IDR`, `FX_TIMESTAMP`, and `FX_SOURCE`. It marks a sample incomplete when required receipt or coordinator event fields are missing, when coordinator payment does not reconcile exactly to the correct LINK/native subscription balance delta, or when subscription activity cannot be isolated; it never silently treats missing fees as zero.

The cost attribution avoids double-counting: the relayer-paid request transaction (execution gas plus Base L1 fee) is added to the coordinator-reported VRF service payment. The coordinator payment must match the observed LINK or native subscription balance delta exactly. The fulfillment receipt remains recorded for operator/network audit but is not added again to the consumer's total when its service charge is already represented by subscription billing. The methodology is documented in [vrf-cost-measurement-guide.md](evidence/vrf-cost-measurement-guide.md), and a synthetic arithmetic self-test has been added to CI for LINK and native billing plus mismatch rejection; synthetic values are not research observations.

Any resulting figure is an indicative testnet cost under the supplied FX assumptions, not a production Rupiah cost. Subscription balance deltas are attributable to a single draw only when no unrelated requests, funding, or withdrawals occur during the measurement interval.

### D. Comparative and usability study preparation

Pre-registered methods are documented in `docs/evidence/comparative-benchmark-protocol.md` and `docs/evidence/usability-evaluation-protocol.md`. In CI Run #52, all three reference runners completed 20 warm-ups and 100 measured samples per path. Database-only (PHP 8.4.28/MySQL 8.4.13 InnoDB/REPEATABLE-READ) measured mean 3.835 ms, median 3.349 ms, P95 3.785 ms; its transaction covers the wallet reserve service, PHP CSPRNG selection and temporary audit insert. Commit-reveal on the local OP-EVM simulator measured mean 2.739 ms, median 2.738 ms, P95 3.052 ms and mean 315,825 gas. Hybrid KapsulChain with a local VRF mock measured mean 4.582 ms, median 4.559 ms, P95 5.069 ms and mean 539,721 gas. DB and EVM timing boundaries are different and must not be directly ranked; both EVM measurements are local simulation, not live Base Sepolia/VRF or production. No participant responses have been collected. The usability protocol includes tasks, consent/data-minimization safeguards and SUS scoring; it contains no fabricated participant results.


### E. Manual live integrated run

The manual execution checklist is available at [manual-sandbox-payment-to-vrf-runbook.md](evidence/manual-sandbox-payment-to-vrf-runbook.md). It requires one real Midtrans Sandbox BCA VA settlement, then sequential pulls against the same wallet, with every top-up, reservation, request, fulfillment, and balance reconciliation linked by IDs. It is a procedure only; no new live payment or integrated VRF run is claimed by this document.


## 11. Addendum: CI-Verified Payment-to-Pull Integration and Benchmark Runners (14 December 2026)

### A. Latest CI verification

[GitHub Actions Run #46](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49214296534) completed with all three jobs **SUCCESS** on commit `1e8f388bdd501186e45c64bb7fc3ee271bdcc41b`:

- Smart contracts: build, TypeScript typecheck, **20 Hardhat tests passing** (11 Solidity, 9 NodeJS), and the deterministic 10,000-vector prize-mapping check.
- Backend: **41 PHPUnit tests, 631 assertions**; MySQL/InnoDB suite **3 tests, 983 assertions**; Playwright browser E2E **4 tests passed**.
- IoT: PlatformIO firmware build and MQTT QoS 1 broker self-test passed. This is a CI build/self-test only, not a physical ESP32 test.

Playwright artifact: [playwright-e2e-artifacts](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49214296534/artifacts/16718800068).

### B. New MySQL payment-to-pull application integration test

`PaymentToPullMySqlIntegrationTest` passed in the MySQL/InnoDB job. It creates a BCA VA top-up order through the Laravel API, processes a signed settlement webhook while mocking the Midtrans Status API response, verifies one wallet credit, creates a machine session, prepares and confirms a pull, and asserts the same wallet transitions from IDR 10,000 available to IDR 10,000 reserved with a pending chain outbox record.

The Midtrans HTTP response and blockchain relayer are mocked. This is application/database integration evidence, not a live BCA VA payment, not an actual relayer submission, and not a live Base Sepolia VRF request. Do not combine it with the separate Midtrans and browser-VRF experiments described above.

### C. Three-architecture reference benchmark

A repeatable local benchmark has been added:
- `backend/scripts/benchmark_database_only.php`: MySQL/InnoDB wallet reservation, CSPRNG prize mapping, and audit insert.
- `contracts/contracts/CommitRevealReference.sol`: minimal commit-reveal research baseline.
- `contracts/scripts/architecture-reference-benchmark.ts`: paired commit-reveal and hybrid EVM paths using a local Chainlink VRF coordinator mock.
- CI is configured for 20 warm-ups and 100 measured samples per path and uploads the raw JSON outputs in the Playwright artifact.

The benchmark is designed to separate the MySQL transaction timing boundary from local EVM timing. All three reference paths completed in [CI Run #52](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49218175388), 20 warm-ups and 100 measured samples per path. Database-only (PHP 8.4.28, MySQL 8.4.13, InnoDB, REPEATABLE-READ) measured mean 3.835 ms, median 3.349 ms, P95 3.785 ms, min 2.844 ms, max 29.825 ms and standard deviation 3.586 ms. Integrity passed: 120 total reservations/ledger/audit rows including warm-ups, available balance Rp0 and reserved balance Rp1,200,000 from an initial Rp1,200,000. Commit-reveal local EVM measured mean 2.739 ms, median 2.738 ms, P95 3.052 ms and mean total gas 315,825.43. Hybrid KapsulChain local EVM + VRF mock measured mean 4.582 ms, median 4.559 ms, P95 5.069 ms and mean total gas 539,720.9. Detailed summaries and interpretation boundaries are in [comparative-benchmark-protocol.md](evidence/comparative-benchmark-protocol.md); raw arrays are stored in [the Run #52 CI artifact](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49218175388/artifacts/16719154343).

The MySQL timing is one database transaction, whereas EVM timing includes local simulated transaction submissions and receipt waits. The two should not be directly ranked as equivalent end-to-end timings. Both EVM designs ran on a local simulated OP EVM; hybrid used a local Chainlink VRF v2.5 mock. They do not measure Base Sepolia latency, external RPC, live VRF fulfillment, subscription billing, or production cost. Commit-reveal remains a minimal baseline with a reveal-withholding liveness risk. No local gas value is converted to Rupiah.

### D. Usability study materials

The participant pack, consent language, facilitator instructions, seven task scenarios, SUS questionnaire, and anonymized 20-row response template have been added under `docs/evidence/`. No participant has been recruited or surveyed. Consequently there is still no empirical usability score or task-completion result.

### E. Remaining live evidence boundary

A live Midtrans-to-Base-Sepolia integrated payment-to-draw run, complete per-draw VRF fee attribution, and real participant usability results remain unverified. Physical ESP32 actuator/sensor testing remains excluded from the requested scope.


## 12. Additional evidence and protocol updates (14 December 2026)

### A. VRF billing evidence

The live VRF batch runner now records the coordinator's `RandomWordsFulfilled` event fields: request ID, subscription ID, `payment`, `nativePayment`, and `success`. The cost analyzer requires successful coordinator billing events and exact reconciliation between `payment` and the matching LINK/native subscription balance delta. It marks any sample with missing receipts, unrelated subscription activity, or a mismatch as incomplete. The request transaction's gas plus Base L1 fee is converted separately; the fulfillment receipt remains an operator/network audit field and is not added again to consumer billing when the coordinator subscription payment is used. A synthetic CI self-test covers LINK/native billing, mismatch rejection, and median arithmetic; the fixtures are not research observations.

Official Chainlink documentation explains that subscription VRF charges are finalized after fulfillment and that only the actual consumed amount is deducted from the subscription; the minimum subscription balance is a required buffer rather than the fee for each draw: https://docs.chain.link/vrf/v2-5/overview/subscription.

### B. Live integrated payment-to-VRF reconciler

`backend/scripts/verify_live_payment_to_vrf.php` provides a read-only check for the same Midtrans order, user, wallet, top-up ledger entry, pull reservation, outbox record, Base Sepolia DrawRecord, fulfillment transaction hash, request ID, and wallet-ledger balance reconciliation. This script does not trigger payment or submit a draw. It must be run only after a real Sandbox settlement and live VRF fulfillment in the same wallet. The integrated live run has not yet been performed.

### C. Usability participant pack

The Indonesian participant pack now contains participant information, consent, researcher contact and data-retention fields, facilitator instructions, seven task scenarios, SUS items, and the requirement for institutional ethics approval when applicable. The anonymized CSV contains blank records only. No human participant has been recruited or surveyed; no usability score is claimed.


## 13. Benchmark result addendum — CI Run #52 (14 December 2026)

Run #52 [completed successfully](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49218175388) with all three CI jobs successful. The backend job ran the MySQL database-only benchmark and the paired local-EVM commit-reveal/hybrid benchmark. Artifact: [playwright-e2e-artifacts](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49218175388/artifacts/16719154343).

| Local reference path | Samples | Mean latency | Median | P95 | Mean gas |
|---|---:|---:|---:|---:|---:|
| MySQL/InnoDB database-only transaction | 100 | 3.835 ms | 3.349 ms | 3.785 ms | — |
| Commit-reveal (Hardhat OP-EVM simulator) | 100 | 2.739 ms | 2.738 ms | 3.052 ms | 315,825.43 |
| Hybrid GachaAuditDraw + local VRF mock (Hardhat OP-EVM simulator) | 100 | 4.582 ms | 4.559 ms | 5.069 ms | 539,720.9 |

These are reference-harness measurements only. The database timing boundary is one MySQL transaction; the local EVM measurements include transaction receipt waits and simulated fulfillment. Do not directly compare them as equal end-to-end times. No local EVM/VRF mock result is a live testnet result or a Rupiah fee estimate.

The latest VRF fee script additionally reads the coordinator `RandomWordsFulfilled` billing event and requires its LINK/native `payment` to reconcile against the matching subscription balance delta. It has CI synthetic test coverage for both billing modes and mismatch rejection. A real per-draw IDR cost is not yet available because a new live VRF batch and dated FX snapshot have not been run/recorded.
