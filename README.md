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

> **Bukti Pengujian & Testnet**: Lihat [docs/VERIFICATION_EVIDENCE.md](./docs/VERIFICATION_EVIDENCE.md) untuk output aktual `hardhat test` (20 passing), `phpunit` (16 tests, 316 assertions), simulasi 100 draw + duplikasi refund, serta tx hash live Chainlink VRF v2.5 di Base Sepolia.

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
