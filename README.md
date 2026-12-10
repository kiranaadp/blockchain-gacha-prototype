# Hybrid Blockchain Gacha Prototype

Prototype sistem **Hybrid Online-to-Offline (O2O) Blockchain Gacha** untuk penelitian transparansi konfigurasi probabilitas dan verifikasi hasil undian oleh pihak ketiga.

## Arsitektur Repository

```text
blockchain-gacha-prototype/
├── contracts/   # Hardhat 3 + Solidity smart contracts (GachaAuditDraw, VRF v2.5, tests)
├── backend/     # (Direncanakan) Laravel REST API, MySQL ledger, Midtrans & relayer worker
└── iot/         # (Direncanakan) Firmware ESP32 + MQTT + aktuator + sensor IR
```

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
