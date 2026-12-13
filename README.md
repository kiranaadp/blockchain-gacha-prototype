# Hybrid Blockchain Gacha Prototype

Prototype sistem **Hybrid Online-to-Offline (O2O) Blockchain Gacha** untuk penelitian transparansi konfigurasi probabilitas dan verifikasi hasil undian oleh pihak ketiga.

## Arsitektur Repository

```text
blockchain-gacha-prototype/
├── contracts/   # Hardhat 3 + Solidity smart contracts (GachaAuditDraw, Timelock, VRF v2.5, tests)
├── backend/     # Laravel 13 REST API, MySQL ledger, Midtrans Sandbox, EIP-712 & relayer worker
├── iot/         # Firmware ESP32 (256dpi/MQTT QoS 1) + NVS FSM + aktuator + sensor IR
└── docs/        # Bukti eksekusi pengujian & transaksi testnet Base Sepolia
```

> **Bukti Pengujian & CI Terbaru**:
> - **Baseline Implementasi (Phase 3.3.4 — Run #17)**: Commit `7297b420143c19e7216719086e785dbb6c7ee24b` — [Run #49112795070](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49112795070) (`completed — success`, `3/3 jobs SUCCESS`, artifact `playwright-e2e-artifacts` ID `16675464034`, `704.787 bytes`).
> - **Validasi Dokumentasi (Phase 3.3.5 — Run #18)**: Commit `97d9db42963e2b99f8f5e0a75c8bebd71904762e` — [Run #49113941933](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49113941933) (`completed — success`, `3/3 jobs SUCCESS`, artifact `playwright-e2e-artifacts` ID `16675439782`, `702.564 bytes`). *(Run #18 memvalidasi repository setelah pembaruan dokumentasi, bukan pengujian ulang eksperimen manual Midtrans/VRF.)*
> - **Smart Contracts (`hardhat test`)**: `20 tests passing` (`11 solidity`, `9 nodejs`), Hardhat build & TypeScript typecheck berhasil
> - **Backend Laravel (`phpunit`)**: `41 tests, 631 assertions`, Vite production build berhasil, dan roundtrip broker TCP MQTT riil tercakup dalam pengujian backend
> - **Playwright Browser E2E (`npm run test:e2e`)**: `4 tests passed` (bagian dari pipeline GitHub Actions CI; mencakup skenario negatif *malformed*, *unregistered*, *expired*, dan *used machine nonce* serta pembatalan tanda tangan EIP-712 — **bukan** bukti settlement Midtrans, transaksi blockchain, maupun pengujian perangkat fisik)
> - **IoT ESP32 & MQTT (CI)**: PlatformIO firmware build (`pio run`, status `[SUCCESS]`) dan MQTT QoS 1 broker self-test (`passed: true`, `qos1_message_count: 8`) berhasil
>
> **Eksperimen Manual Sandbox & Testnet (Terpisah dari CI)**:
> - **Midtrans Sandbox (BCA VA vs QRIS)**: BCA Virtual Account Sandbox `GCH-20261213-PNDOPLD4` (`Rp10.000`, bukan uang sungguhan) berstatus `COMPLETED` (`PENDING` → `SETTLED`, 1× `TOPUP_CREDIT`, replay aman). Metode **QRIS** berstatus `BLOCKED` karena simulator mengembalikan `"Transaction is unsuccessful."` — detail di [docs/evidence/midtrans-sandbox-settlement.md](./docs/evidence/midtrans-sandbox-settlement.md).
> - **Blockchain & VRF (Base Sepolia)**: Eksperimen browser-to-Base-Sepolia VRF (`Pull ID: 0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0`, `requestTx: 0x2a2ad503...`, `fulfillTx: 0x2987d67c...`) berstatus **`COMPLETED — DOCUMENTED EVIDENCE`** (`FULFILLED` dengan *injected EIP-1193 provider* menggunakan test wallet, bukan GUI MetaMask, dan saldo *test fixture* `Rp10.000` yang disuntikkan terpisah). Eksperimen BCA VA dan eksperimen VRF ini merupakan **dua eksperimen terpisah** (belum dibuktikan sebagai satu alur *payment-to-draw* terintegrasi) — detail di [docs/evidence/browser-vrf-testnet.md](./docs/evidence/browser-vrf-testnet.md).
> - **Batasan Penelitian**: Pengeluaran fisik perangkat ESP32 (`DISPENSED`) dan evaluasi usability dengan partisipan (`NOT TESTED`) belum dilakukan; VRF `FULFILLED` (`dispense_job = PREPARED`, `reserved_balance = Rp10.000`) tidak sama dengan pengeluaran fisik.
>
> Lihat [docs/VERIFICATION_EVIDENCE.md](./docs/VERIFICATION_EVIDENCE.md) untuk rincian bukti transaksi testnet Base Sepolia, verifikasi kriptografi, serta batasan pengujian, dan [docs/KAPSULCHAIN_LARAVEL_INTEGRATION.md](./docs/KAPSULCHAIN_LARAVEL_INTEGRATION.md) untuk dokumentasi aplikasi pemain Laravel 13.

## Pembagian Tanggung Jawab

- **MySQL + Laravel Backend**: Identitas pengguna, status pembayaran fiat (Midtrans Sandbox), saldo `available` / `reserved` (integer IDR, append-only ledger), dan relayer/outbox.
- **Smart Contract (`GachaAuditDraw.sol`)**: Konfigurasi peluang (immutable per versi), verifikasi otorisasi EIP-712 (pemain + backend), Chainlink VRF v2.5 (subscription method), pemetaan hadiah deterministik, dan pencatatan bukti refund on-chain.
- **Perangkat IoT (ESP32)**: Eksekusi pengeluaran fisik melalui MQTT dengan penyimpanan state persisten dan sensor konfirmasi.

## Setup Smart Contracts (`contracts/`)

```bash
cd contracts
npm install
cp .env.example .env
npx hardhat test
```

> **Keamanan**: Jangan pernah melakukan commit file `.env`, private key deployer/relayer/signer, `MIDTRANS_SERVER_KEY`, atau secret perangkat ke repository.
