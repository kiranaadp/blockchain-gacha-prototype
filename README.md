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
> - **Commit Terverifikasi**: `e6959de3434af73ceb1a9f9a57ef3fa006c9780c`
> - **GitHub Actions CI**: [Run #49093507168](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49093507168) (`3/3 jobs SUCCESS`)
> - **Smart Contracts (`hardhat test`)**: `20 tests passing` (`11 solidity`, `9 nodejs`)
> - **Backend Laravel (`phpunit`)**: `39 tests, 606 assertions`
> - **Playwright Browser E2E (`npm run test:e2e`)**: `4 tests passed` (bagian dari pipeline GitHub Actions CI; mencakup skenario negatif *malformed*, *unregistered*, *expired*, dan *used machine nonce* serta pembatalan tanda tangan EIP-712; screenshot & hasil uji tersedia pada workflow artifact `playwright-e2e-artifacts` ID `16667717053`, `704.575 bytes`)
> - **Midtrans Sandbox Live Settlement**: BCA VA `GCH-20261213-PNDOPLD4` (`Rp10.000`) terverifikasi `SETTLED` via simulator resmi + webhook HTTPS (`TOPUP_CREDIT` 1×, replay aman); QRIS simulator berstatus `BLOCKED` (`"Transaction is unsuccessful."`) — detail di [docs/evidence/midtrans-sandbox-settlement.md](./docs/evidence/midtrans-sandbox-settlement.md)
> - **Browser-to-Blockchain Live VRF (Base Sepolia)**: Pull ID `0x61826b91999746345e5058d50e6f4828f5f32a92409c90fca07a08fa900c0ef0` terverifikasi `FULFILLED` end-to-end (`requestTx: 0x2a2ad503...`, `fulfillTx: 0x2987d67c...`) dan cocok 100% pada `/verify` & `getDraw()` — detail di [docs/evidence/browser-vrf-testnet.md](./docs/evidence/browser-vrf-testnet.md)
> - **IoT ESP32 & MQTT**: PlatformIO firmware build (`pio run`) di CI dan MQTT QoS 1 broker self-test (`passed: true`) berhasil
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
