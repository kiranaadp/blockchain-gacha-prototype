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
> - **Smart Contracts (`hardhat test`)**: `20 tests passing` (`11 solidity`, `9 nodejs`)
> - **Backend Laravel (`phpunit`)**: `38 tests, 600 assertions`
> - **Browser E2E (`playwright test`)**: `4 tests passed` (bagian dari pipeline GitHub Actions CI; screenshot & test results diunggah sebagai workflow artifacts `playwright-e2e-artifacts`)
> - **IoT ESP32 & MQTT**: PlatformIO firmware build (`pio run`) di CI dan MQTT QoS 1 broker self-test (`passed: true`) berhasil
> - **GitHub Actions CI Run (Baseline Terverifikasi)**: [Run #49090058327](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49090058327) (`3/3 jobs success` pada commit `6569e56`; revisi Phase 3.2.2 menambahkan cakupan *expired nonce* + allowlist error listener ketat dan siap dijalankan pada push berikutnya)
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
