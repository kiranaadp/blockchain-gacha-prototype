# Evidence: Midtrans Sandbox Settlement Experiment (Phase 3.3.1)

## 1. Ringkasan Status
- **BCA Virtual Account Settlement (Live Sandbox + Tunnel + Webhook)**: **PASS (`COMPLETED`)**
- **Webhook Idempotency & Duplicate Replay (Live Payload)**: **PASS (`COMPLETED`)**
- **QRIS Sandbox Settlement**: **BLOCKED** (Charge & pending webhook **PASS**; Midtrans QRIS Sandbox Simulator mengembalikan `"Transaction is unsuccessful."`)

## 2. Tabel Perbandingan Tahap (BCA VA vs QRIS)

| Tahap | BCA VA (`GCH-20261213-PNDOPLD4`) | QRIS (`GCH-20261213-CUIT3YYQ` / `JSNUUGGC`) |
| :--- | :--- | :--- |
| **Charge berhasil** | **PASS** (`201 pending`, Rp10.000) | **PASS** (`201 pending`, Rp10.000) |
| **Simulator payment completed** | **PASS** (via `simulator.sandbox.midtrans.com/bca/va/index`) | **BLOCKED** (simulator mengembalikan `"Transaction is unsuccessful."`) |
| **Midtrans status settlement** | **PASS** (`transaction_status = settlement`, `2026-12-13 18:25:22`) | **FAIL / BLOCKED** (tetap `pending` / `expire`) |
| **Webhook diterima** | **PASS** (`PaymentWebhookEvent` ID `4` via Cloudflare HTTPS tunnel) | **PASS** (hanya event `pending` / `expire`) |
| **Signature valid** | **PASS** (`signature_valid = true`) | **PASS** (`signature_valid = true` untuk event `pending`/`expire`) |
| **Status API verified** | **PASS** (`status_api_verified = true`, `currency = IDR`, `gross_amount = 10000.00`) | **PASS** (terverifikasi `pending`/`expire`) |
| **Wallet credit** | **PASS** (`TOPUP_CREDIT` ID `24`, saldo `0` → `10000`) | **BLOCKED** (tidak ada settlement, saldo tidak dikredit untuk QRIS) |
| **Duplicate webhook aman** | **PASS** (2× replay HTTP `200`, `already_processed = true`, saldo tetap `10000`, `TOPUP_CREDIT = 1`) | **PASS (PHPUnit `Http::fake`)** |

## 3. Rincian Bukti Settlement BCA VA (`GCH-20261213-PNDOPLD4`)
- **Order ID**: `GCH-20261213-PNDOPLD4` (`va`, `bca`, `Rp10.000`)
- **Status Awal**: `PENDING` (`provider_status = pending`)
- **Settlement Time**: `2026-12-13T11:55:26+00:00` (`processed_at` webhook `PaymentWebhookEvent` ID `4`)
- **Status Akhir**: `local_status = SETTLED`, `provider_status = settlement`
- **Wallet (`id = 9`)**:
  - Saldo sebelum: `Rp0`
  - Saldo sesudah: `Rp10.000` (selisih `+Rp10.000`)
  - Entri `WalletLedger`: `1` entri `TOPUP_CREDIT` (`idempotency_key: topup:GCH-20261213-PNDOPLD4`)
- **Uji Replay Duplikat**: 2 kali pengiriman ulang payload settlement asli → kedua respons HTTP `200` (`already_processed: true`), saldo tetap `Rp10.000`, jumlah `TOPUP_CREDIT` tetap `1`.

## 4. Temuan Teknis & Perbaikan Selama Eksperimen
1. **Prioritas Ketat Signature Secret Key (`MIDTRANS_SIGNATURE_SECRET_KEY`)**: Pada portal Midtrans Sandbox, Core API (`/v2/charge` & `/v2/{id}/status`) selalu memakai `MIDTRANS_SERVER_KEY` (`SB-Mid-server-...`), sedangkan `MidtransService::verifyWebhookSignature()` menerapkan prioritas tunggal yang ketat: (1) jika `MIDTRANS_SIGNATURE_SECRET_KEY` terisi, hanya kunci tersebut yang diterima (kunci lama ditolak); (2) jika kosong, memakai `MIDTRANS_WEBHOOK_SERVER_KEY` (deprecated legacy fallback); (3) jika keduanya kosong, `MIDTRANS_SERVER_KEY` hanya dipakai apabila `MIDTRANS_ALLOW_SERVER_KEY_WEBHOOK_FALLBACK=true` (default `false`).
2. **Panjang Kolom `processing_status` di MySQL**: Migrasi `2026_12_13_000004_widen_payment_webhook_processing_status.php` memperlebar `payment_webhook_events.processing_status` dari `VARCHAR(24)` menjadi `VARCHAR(64)` agar status `REJECTED_INVALID_SIGNATURE` (26 karakter) tidak memicu `SQLSTATE[22001]` di MySQL.
