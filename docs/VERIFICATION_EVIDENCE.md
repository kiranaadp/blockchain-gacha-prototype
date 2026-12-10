# Bukti Eksekusi Pengujian & Transaksi Testnet (Base Sepolia)

Dokumen ini mencatat output aktual seluruh pengujian otomatis, simulasi lokal, dan transaksi on-chain live di **Base Sepolia (Chain ID `84532`)** yang dijalankan pada **11 Desember 2026** (commit codebase sebelum dokumen ini: `f5210f1`).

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
  - `GachaAuditDraw` (EIP-712 + VRF fulfillment + re-verify; refund once + duplicate reject — 2 tests) — PASSED
  - `GachaConfigVersioning` (`configHash` match, TimelockController delay & lifecycle, invalid/unauthorized rejection — 3 tests) — PASSED
  - `GachaIgnitionAndVrfSetup` (deploy `GachaTimelockController` + `GachaAuditDraw` via Ignition — 1 test, `302ms`) — PASSED
  - `RelayerCliBridge` (dual signature EIP-712 `relayer-cli.mjs` -> `requestDraw` — 1 test, `2023ms`) — PASSED

---

## 2. Simulasi Teknis On-Chain & Config Versioning (`contracts/`)

### A. Verifikasi Config Versioning (`verify:config`)

Perintah:
```bash
npx hardhat run scripts/verify-config-versioning.ts
```

Output aktual (`hardhatOp`, Chain ID `31337`):
- `[Config v1]`: `proposeConfig` tx `0x3d0dfb3a820e36bfdcef9d32ecd6e92bbdbb9747a4c441b22ef92252d993945e` (`gasUsed=301287`), `activateConfig` tx `0x8d83780b9de7050bd7e4e12f23c8992818fe13b3d52436f26a411af49bbcbcaa` (`gasUsed=38745`), `hash match: true` (`0x2c644565ff86b8a6da7ed215396c9d6d272a4085974759f7f357a67d6b7a73cf`)
- `[Config v2]`: `hash match: true` (`0xa2be643d165f91e75dec45fa32666877441e983915bb6014950970da4108354a`), `activeVersion: 2n`
- `[Historical Re-verification]` (`randomWord=96`): `v1 -> PRIZE_SSR`, `v2 -> PRIZE_SECRET`

### B. Simulasi Duplikasi Refund & Re-verifikasi 100 Draw (`run-technical-tests-onchain.ts`)

Perintah:
```bash
npx hardhat run scripts/run-technical-tests-onchain.ts
```

Output JSON aktual:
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
    "contract": "0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8",
    "pull_id": "0xd64f0ee352576199ceb6c8c647067306c9d3cd84b68550c4580ff4b90064f8d7",
    "config_version": 1,
    "config_hash_match": true,
    "prize_match": true,
    "random_word": "29802491767325304976146514034761470567741463323071815177923936327664787909504",
    "prize_id": "0x9a8bfde2c7e3b3ba38c642f362cf7c08467e722902f42e727db5d263b3a4382d"
  }
}
```

---

## 3. Backend Laravel Integration & Unit Tests (`backend/`)

Perintah:
```bash
cd backend
php vendor/bin/phpunit --testdox
```

Output aktual (`PHP 8.4.27`, `PHPUnit 12.5.48`, `sqlite :memory:`):
- **Total**: **OK (`16 tests`, `316 assertions`)**, durasi `14.934s`
- `ApiDatabaseIntegration` (2 tests): register/login/profile/signer wallet/active config; ledger idempotency & non-negative invariants
- `BlockchainRelayer` (3 tests): real EIP-712 signing via `relayer-cli.mjs`; `PullController` player + backend signature verification; `outbox:process-chain` (`requestDraw`, `chain:sync-draws`, `recordRefund`)
- `Esp32MqttIntegration` (4 tests): dynamic QR session, QoS 1 duplicate `DISPENSED` idempotency, `UNKNOWN` lock until reconcile, failed dispense refund + on-chain audit queue
- `MidtransIntegration` (4 tests): QRIS idempotency/integer validation, VA encryption & invalid webhook rejection, 35x webhook replay protection, HTTP 503 failure handling
- `PullApi` (1 test): prepare, confirm, audit, single-use nonce
- `Example` (2 tests): unit & feature smoke tests

---

## 4. Bukti Transaksi Live Testnet Base Sepolia (`84532`)

### A. Deployment & VRF v2.5 Subscription Setup

- **GachaAuditDraw Contract**: `0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8` ([BaseScan](https://sepolia.basescan.org/address/0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8))
- **Deploy Transaction Hash**: `0xce066e1ed9f3f317b1ae5f3cd3a9168bbe9e65949d8aa41b9dd8d748fcdf4148` (Block `69996150`, [BaseScan](https://sepolia.basescan.org/tx/0xce066e1ed9f3f317b1ae5f3cd3a9168bbe9e65949d8aa41b9dd8d748fcdf4148))
- **Chainlink VRF v2.5 Coordinator**: `0x5C210eF41CD1a72de73bF76eC39637bB0d3d7BEE`
- **VRF Subscription ID**: `104711352466769628793423681065378748054178615112608103902429450390189079324235`

Hasil verifikasi `npx hardhat run scripts/testnet-vrf-setup.ts --network baseSepolia`:
- `Sub Owner`: `0x34029B4540fc2b4Ad7cD908e2c5dd899e3922fAE`
- `Sub LINK Balance`: `4999599299052646033 juels`
- `Consumer Registered`: `true`
- `Active Config Version`: `1`

### B. Eksekusi Live Chainlink VRF v2.5 Draw

Perintah:
```bash
npx hardhat run scripts/testnet-vrf-draw.ts --network baseSepolia
```

Output aktual live Base Sepolia:
- **Pull ID**: `0x700feaa49cef6400362ea3b9fc6a0877d71ec493166b66c5901d462fa7cd101c`
- **Request Tx Hash**: `0x76524d9660b84dab6b494a8008de0c0ed38c34d306284143222796bbbb6c03b9` ([BaseScan](https://sepolia.basescan.org/tx/0x76524d9660b84dab6b494a8008de0c0ed38c34d306284143222796bbbb6c03b9))
  - Block: `70030165`, Gas Used: `337710`, Effective Gas Price: `6000000`
- **VRF Request ID**: `58693098368121565263054516416271291337446835125043086111062249377499348517336`
- **Fulfill Tx Hash**: `0x8e3387ead2199f2cae8f1c6284948d77442e04a99b6aa19407538a85655e85f9` ([BaseScan](https://sepolia.basescan.org/tx/0x8e3387ead2199f2cae8f1c6284948d77442e04a99b6aa19407538a85655e85f9))
  - Block: `70030179`
- **Random Word**: `90524207979498454901701571753724916913762643999606479511082247486389498000473`
- **Prize ID**: `0xd2ee704a1a09cfea6abdac90bc7611b1d246b24eed71e05e43ecf5876c22df03`
- **Re-verify Match**: `true`
- **Fulfillment Latency**: `6220 ms`

---

## 5. Catatan Cakupan & Batasan Lingkungan Pengujian

1. **Deployment Base Sepolia (`0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8`)**: Kontrak yang aktif di Base Sepolia saat pengujian ini adalah deployment awal sebelum penambahan `GachaTimelockController` + `minActivationDelay` (Temuan 1). Pengujian governance Timelock penuh dijalankan pada local blockchain (`npx hardhat test` / `GachaIgnitionAndVrfSetup.ts`), sedangkan deployment ulang dengan modul Ignition terbaru ke Base Sepolia dapat dilakukan melalui `npm run deploy:base-sepolia`.
2. **Firmware ESP32 & Broker MQTT Fisik**: Pengujian MQTT QoS 1 pada Laravel (`Esp32MqttIntegrationTest`) menggunakan mock/fake `MqttPublisher` di PHPUnit. Kompilasi firmware [iot/esp32_gacha](../iot/esp32_gacha/src/main.cpp) (`pio run`) dan uji paket terhadap broker Mosquitto/perangkat ESP32 fisik belum dijalankan di host Windows ini karena PlatformIO CLI dan broker MQTT tidak terpasang.
