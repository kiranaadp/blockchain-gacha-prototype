# Evidence: Midtrans Sandbox Settlement Experiment (Phase 3.3)

## 1. Ringkasan Status
- **Create QRIS / BCA VA (Live Sandbox API)**: **PASS** (`201 pending`)
- **Complete Sandbox Payment & Live Webhook Settlement**: **BLOCKED**
- **Automated Webhook & Ledger Security Suite (PHPUnit `Http::fake`)**: **PASS**

## 2. Konfigurasi Sandbox yang Diaudit
- `MIDTRANS_IS_PRODUCTION=false`
- `MIDTRANS_SERVER_KEY`: terkonfigurasi di `backend/.env` (diredaksi)
- `MIDTRANS_CLIENT_KEY`: terkonfigurasi di `backend/.env` (diredaksi)
- Endpoint webhook Laravel: `POST /api/v1/webhooks/midtrans` (`MidtransWebhookController`)
- Verifikasi signature: `SHA-512(order_id + status_code + gross_amount + server_key)` + verifikasi silang Status API `GET /v2/{order_id}/status` (order_id, `gross_amount`, `currency`).

## 3. Bukti Order Live Sandbox (`api.sandbox.midtrans.com`)
| Order ID | Metode | Nominal | Charge HTTP / Status | Status API | Keterangan |
| :--- | :--- | ---: | :--- | :--- | :--- |
| `GCH-QA-QRIS-20261213071724` | `qris` | Rp15.000 | `201` (`pending`) | `pending` | Mengembalikan `qr_code_url`, `qr_string`, `expires_at` (`2026-12-13 14:32:23`) |
| `GCH-QA-VA-20261213071724` | `va` (`bca`) | Rp25.000 | `201` (`pending`) | `pending` | Mengembalikan `bank_code: bca`, `va_number`, `expires_at` (`2026-12-14 14:17:25`) |
| `GCH-SBX-20261210191956-8b5b32` | `va` (`bca`) | Rp10.000 | `201` (`pending`) | `pending` | Order awal verifikasi `MidtransService` |

## 4. Hambatan (`BLOCKED`) & Langkah Lanjutan
1. Tidak ada HTTPS tunnel (`ngrok` / `cloudflared`) yang terpasang untuk mengekspos `/api/v1/webhooks/midtrans` dari localhost ke server Midtrans Sandbox.
2. Pembayaran belum diselesaikan melalui Midtrans Sandbox Payment Simulator sehingga `transaction_status` masih `pending` (saldo wallet belum berubah — sesuai aturan keamanan bahwa `201 pending` bukan settlement).
3. **Langkah konkret untuk membuka blokir**:
   - Jalankan tunnel HTTPS lokal (mis. `ngrok http 8000`) dan daftarkan `<tunnel_url>/api/v1/webhooks/midtrans` pada Payment Notification URL di Midtrans Sandbox Dashboard.
   - Buat order top-up dari `/wallet`, selesaikan pembayaran di `https://simulator.sandbox.midtrans.com`, lalu verifikasi status `SETTLED` dan penambahan saldo `WalletLedger` (`TOPUP_CREDIT`) tepat 1 kali.
