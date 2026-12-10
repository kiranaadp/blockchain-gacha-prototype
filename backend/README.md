# Backend Laravel — Hybrid Blockchain Gacha Prototype

Layanan backend Laravel 13 (`PHP ^8.3`, Laravel Sanctum, `php-mqtt/client`) untuk mengoordinasikan identitas pengguna, wallet ledger integer IDR, pembayaran Midtrans Sandbox, tanda tangan EIP-712, relayer smart contract `GachaAuditDraw` (Base Sepolia), serta kontrol pengeluaran mesin fisik ESP32 melalui MQTT QoS 1.

## Tanggung Jawab Utama

- **Wallet Ledger & Idempotensi (`WalletLedgerService`)**: Menyimpan saldo `available_balance` dan `reserved_balance` dalam satuan integer IDR (tanpa floating point) secara append-only, sehingga webhook/retry tidak mengkredit atau me-refund ganda.
- **Pembayaran Fiat Midtrans Sandbox (`MidtransClient`, `MidtransWebhookController`)**: Mendukung QRIS Core API dan Bank Transfer VA terenkripsi dengan verifikasi SHA-512 signature webhook Midtrans (`order_id + status_code + gross_amount + serverKey`).
- **Otorisasi Pull EIP-712 & Relayer (`PullController`, `ViemBlockchainRelayer`, `BlockchainOutboxService`)**:
  - `POST /api/v1/pulls/prepare` membuat `pull_id`, mengunci sesi mesin single-use, me-reserve saldo, dan menyiapkan EIP-712 `PullAuthorization` typed data.
  - `POST /api/v1/pulls/{pull_id}/confirm` memverifikasi signature EIP-712 pemain secara kriptografis melalui bridge [relayer-cli.mjs](../contracts/scripts/relayer-cli.mjs), menandatangani otorisasi backend (`BACKEND_SIGNER_KEY`), dan memasukkan job `SUBMIT_DRAW_ONCHAIN` ke outbox.
  - Worker `outbox:process-chain` mengirim `requestDraw(...)` dan `recordRefund(...)` ke `GachaAuditDraw`, sedangkan `chain:sync-draws` memantau hasil Chainlink VRF v2.5 (`DrawFulfilled` / `DrawCancelled`).
- **Koordinasi IoT & State Mesin (`DispenseService`, `PhpMqttPublisher`, `MqttListenCommand`)**: Mengirim perintah dispense (`cmd/dispense`) dan rekonsiliasi (`cmd/reconcile`) melalui MQTT QoS 1, serta menerima telemetri (`telemetry/dispense`, `telemetry/heartbeat`) dengan penguncian status `UNKNOWN` apabila terjadi kegagalan daya di tengah aktuasi.

## Struktur Endpoint API (`/api/v1`)

| Method | Path | Auth | Fungsi |
| --- | --- | --- | --- |
| `GET` | `/api/v1/health` | Publik | Cek koneksi DB & `active_config_version` / `active_config_hash` |
| `POST` | `/api/v1/auth/register` | Publik | Registrasi pengguna & pembuatan wallet IDR |
| `POST` | `/api/v1/auth/login` | Publik | Login & penerbitan token Sanctum |
| `GET` | `/api/v1/configs/active` | Publik | Konfigurasi peluang aktif |
| `GET` | `/api/v1/pulls/{pull_id}/audit` | Publik | Data audit publik pull (EIP-712, VRF, config hash, status) |
| `POST` | `/api/v1/webhooks/midtrans` | Signature SHA-512 | Webhook settlement/expire/cancel Midtrans Sandbox |
| `GET` | `/api/v1/me` | Sanctum | Profil pengguna |
| `GET` | `/api/v1/me/signers/challenge` | Sanctum | Terbitkan challenge acak (`nonce` + `expires_at` 5 menit, single-use) untuk signer linking |
| `POST` | `/api/v1/me/signers` | Sanctum | Tautkan alamat EVM signer setelah verifikasi signature EIP-191 & konsumsi challenge |
| `GET` | `/api/v1/wallet` | Sanctum | Saldo wallet & riwayat mutasi ledger |
| `POST` / `GET` | `/api/v1/topups`, `/api/v1/topups/{order_id}` | Sanctum | Buat (`CREATING` atomik + rekonsiliasi `/v2/{order_id}/status` bila ambigu -> `UNKNOWN_PROVIDER_STATE`) & cek top-up |
| `POST` | `/api/v1/pulls/prepare` | Sanctum | Reserve saldo & siapkan EIP-712 `PullAuthorization` |
| `POST` | `/api/v1/pulls/{pull_id}/confirm` | Sanctum | Verifikasi signature pemain & antrekan `SUBMIT_DRAW_ONCHAIN` |
| `GET` | `/api/v1/pulls/{pull_id}` | Sanctum | Status pull, dispense, dan refund |
| `POST` | `/api/v1/device/v1/machines/{code}/sessions` | HMAC Device | Pembuatan sesi QR dinamis oleh ESP32 |
| `POST` | `/api/v1/device/v1/dispense/{dispense_id}/status` | HMAC Device | Pelaporan status dispense via HTTP fallback |
| `GET` | `/api/v1/operator/dispense-jobs` | Sanctum + Operator | Daftar pekerjaan dispense (default `?status=UNKNOWN`) |
| `POST` | `/api/v1/operator/dispense-jobs/{dispense_id}/reconcile` | Sanctum + Operator | Rekonsiliasi manual job `UNKNOWN` (`DISPENSED`/`FAILED`) + `cmd/reconcile` |

## Setup Lokal & Konfigurasi

1. Salin `backend/.env.example` menjadi `backend/.env` dan sesuaikan variabel database (`DB_HOST`, `DB_PORT`, `DB_DATABASE=blockchain_gacha`), Midtrans (`MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`), blockchain (`RPC_URL`, `CHAIN_ID=84532`, `GACHA_CONTRACT_ADDRESS`, `RELAYER_PRIVATE_KEY`, `BACKEND_SIGNER_KEY`, `REFUND_ATTESTOR_KEY`), dan MQTT (`MQTT_HOST`, `MQTT_PORT`, `MQTT_QOS=1`).
2. Pastikan dependency kontrak di `../contracts` (`npm install`) sudah terpasang karena bridge `relayer-cli.mjs` menggunakan `viem` dari `contracts/node_modules`.
3. Jalankan instalasi & seeder:
   ```bash
   cd backend
   composer install
   php artisan key:generate
   php artisan migrate --seed
   ```

## Menjalankan Worker & Pengujian

- **API Server**: `php artisan serve`
- **Relayer On-Chain**: `php artisan outbox:process-chain --limit=25` (atomic `PENDING -> PROCESSING` claim + auto-reclaim lease `OUTBOX_PROCESSING_LEASE_SECONDS`)
- **Sinkronisasi Hasil & Timeout VRF**: `php artisan chain:sync-draws --limit=25` (otomatis memanggil `cancelPendingDraw` + refund off-chain saat melewati `minCancelDelay`)
- **Dispatcher MQTT QoS 1**: `php artisan outbox:dispatch-mqtt --limit=25` (atomic `PENDING -> PROCESSING` claim + auto-reclaim lease)
- **Listener Telemetri MQTT QoS 1**: `php artisan mqtt:listen`
- **Rekonsiliasi Operator CLI**: `php artisan dispense:reconcile {dispense_id} {DISPENSED|FAILED} --reason=...`
- **Suite Pengujian PHPUnit**:
  ```bash
  php vendor/bin/phpunit --testdox
  ```
