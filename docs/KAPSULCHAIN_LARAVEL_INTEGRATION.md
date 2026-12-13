# KapsulChain Player Application — Laravel 13 Integration Guide

Dokumen ini menjelaskan integrasi prototipe antarmuka mobile **KapsulChain** (12 layar referensi Stitch) ke dalam aplikasi **Laravel 13** di direktori `backend/`.

---

## 1. Tujuan Penelitian & Threat Model (Threat T5)

Implementasi ini berfokus pada pembuktian alur **Threat T5** (pencegahan operator menyembunyikan atau memanipulasi catatan undian):

1. Pemain melakukan gacha pull melalui aplikasi web mobile Laravel (`390 × 844 px`).
2. Backend Laravel menghasilkan **Pull ID unik 66 karakter** (`0x` + 64 hex) melalui `POST /api/v1/pulls/prepare`.
3. Aplikasi menampilkan Pull ID penuh asli dari `data.pull_id` (tidak pernah dibuat di frontend).
4. Pemain dapat menyalin Pull ID penuh dan menemukannya kembali di **Riwayat Transaksi (`/history`)**.
5. Pemain atau pihak ketiga dapat memverifikasi Pull ID tersebut pada **Verify Your Draw (`/verify`)** yang memanggil `GET /api/v1/pulls/{pull_id}/audit`.
6. Halaman audit menampilkan data asli backend/blockchain, serta membedakan kondisi *valid & menunggu on-chain*, *selesai (fulfilled)*, *format tidak valid*, *tidak ditemukan*, *gagal koneksi*, dan *refund*.

---

## 2. Daftar Halaman & Named Routes Laravel

Didefinisikan pada `backend/routes/web.php`:

| Route | Nama Route | Auth | Layar / Fungsi |
| :--- | :--- | :--- | :--- |
| `GET /` | `player.splash` | Publik | Splash Screen |
| `GET /onboarding` | `player.onboarding` | Publik | Onboarding |
| `GET /login` | `player.login` | Guest | Login Pemain |
| `POST /login` | `player.login.submit` | Guest | Proses Login Session Web |
| `GET /register` | `player.register` | Guest | Registrasi Pemain |
| `POST /register` | `player.register.submit` | Guest | Proses Registrasi + Wallet IDR |
| `POST /logout` | `player.logout` | Auth | Logout & Invalidate Session |
| `GET /verify` | `player.verify` | Publik | Verify Your Draw / Public Audit |
| `GET /dashboard` | `player.dashboard` | Auth | Player Dashboard |
| `GET /wallet` | `player.wallet` | Auth | Wallet & Top-Up (Midtrans Sandbox) |
| `GET /scan` | `player.scan` | Auth | Scan Gacha Machine (QR / Manual) |
| `GET /pull/confirmation` | `player.pull.confirmation` | Auth | Pull Confirmation & EIP-712 Signing |
| `GET /pulls/{pull_id}/receipt` | `player.pulls.receipt` | Auth (Owner) | Pull ID Receipt (Full 66 chars) |
| `GET /pulls/{pull_id}/result` | `player.pulls.result` | Auth (Owner) | Draw Result & Separate Dispense Status |
| `GET /history` | `player.history` | Auth | Riwayat Transaksi (Pull / Top-Up / Refund) |
| `GET /profile` | `player.profile` | Auth | Profile, Linked Signer & Settings |

---

## 3. Struktur Blade Views & Komponen

```text
backend/resources/views/
├── layouts/
│   └── player.blade.php
├── components/
│   ├── bottom-navigation.blade.php
│   ├── pull-id-card.blade.php
│   ├── status-badge.blade.php
│   ├── transaction-item.blade.php
│   └── wallet-card.blade.php
└── player/
    ├── splash.blade.php
    ├── onboarding.blade.php
    ├── login.blade.php
    ├── register.blade.php
    ├── dashboard.blade.php
    ├── wallet.blade.php
    ├── scan.blade.php
    ├── pull-confirmation.blade.php
    ├── receipt.blade.php
    ├── draw-result.blade.php
    ├── history.blade.php
    ├── audit.blade.php
    └── profile.blade.php
```

Controller baru:
- `backend/app/Http/Controllers/Web/PlayerAuthController.php`
- `backend/app/Http/Controllers/Web/PlayerController.php`

---

## 4. Organisasi Aset Frontend (Vite & Tailwind v4)

- **Gambar lokal**: diekstrak dari base64 / diunduh dari referensi Stitch ke `backend/public/images/kapsulchain/`:
  - `capsule-mascot.png`
  - `machine-daruma.png`
  - `prize-mint-neko.png`
  - `prize-origami-kitsune.png`
- **CSS Theme**: `backend/resources/css/kapsulchain.css` (token warna warm ivory `#FDF9F1`, midnight navy `#141B2D`, vermilion `#C12202` / `#F04424`, tertiary `#006C49`, tipografi `Wix Madefor Display`, `Instrument Sans`, `Source Code Pro`).
- **Modular JS**: `backend/resources/js/kapsulchain/`:
  - `app.js` — entry point
  - `utils.js` — `apiFetch` (CSRF + same-origin credentials), clipboard copy, toggle Pull ID, network switcher Base Sepolia
  - `wallet.js` — Top-up QRIS/VA Midtrans Sandbox dengan `Idempotency-Key` & cek status
  - `scan.js` — Kamera `BarcodeDetector` + fallback input manual JSON/nonce
  - `pull.js` — `POST /api/v1/pulls/prepare` → MetaMask `eth_signTypedData_v4` → `POST /api/v1/pulls/{pull_id}/confirm`
  - `result.js` — Polling terbatas (maks 20×, interval 4 detik) dengan pemisahan status VRF vs dispense fisik
  - `history.js` — Pencarian, filter chip, modal detail Pull ID penuh
  - `audit.js` — Pencarian audit publik dengan 6 state UI & link BaseScan khusus hash valid
  - `profile.js` — Penautan signer EVM (`personal_sign`) & modal konfirmasi logout
- **Vite Config**: `backend/vite.config.js` telah ditambahkan input `resources/css/kapsulchain.css` dan `resources/js/kapsulchain/app.js`.

---

## 5. Arsitektur Autentikasi

- Menggunakan **Laravel Web Session (`web` guard)** dengan cookie `HttpOnly` dan proteksi **CSRF**.
- `backend/bootstrap/app.php` mengaktifkan `$middleware->statefulApi();` agar request `fetch('/api/v1/...')` dari browser yang sama otomatis terautentikasi oleh Sanctum melalui session cookie tanpa menyimpan bearer token di `localStorage` atau `sessionStorage`.
- Private key dan seed phrase pengguna **tidak pernah** diminta atau disimpan oleh aplikasi.

---

## 6. Pemetaan Integrasi API

### API Lama yang Digunakan Kembali (Tidak Diubah Kontraknya)
- `GET /api/v1/me`
- `GET /api/v1/me/signers/challenge`
- `POST /api/v1/me/signers`
- `GET /api/v1/configs/active`
- `GET /api/v1/wallet`
- `POST /api/v1/topups`
- `GET /api/v1/topups/{order_id}`
- `POST /api/v1/pulls/prepare`
- `POST /api/v1/pulls/{pull_id}/confirm`
- `GET /api/v1/pulls/{pull_id}`
- `GET /api/v1/pulls/{pull_id}/audit` (ditambah field non-breaking: `pull_status`, `machine_code`, `created_at`)

### API Tambahan Minimal (Aditif)
| Endpoint | Auth | Alasan |
| :--- | :--- | :--- |
| `GET /api/v1/machines` | Publik | Menampilkan metadata aman mesin aktif (`machine_code`, `name`, `status`, `last_seen_at`) tanpa secret perangkat |
| `GET /api/v1/topups` | Auth | Daftar paginated order top-up milik user login |
| `GET /api/v1/pulls` | Auth | Daftar paginated pull milik user login untuk riwayat transaksi |

Tidak ada perubahan skema database (migrasi lama tetap utuh).

---

## 7. Alur Pull ID & Konfirmasi EIP-712

1. Pemain memindai QR sesi mesin (atau memasukkan `machine_id`, `machine_nonce`, `config_version` dari sesi perangkat valid).
2. Halaman `/pull/confirmation` menyiapkan satu `Idempotency-Key` per percobaan pull dan memanggil `POST /api/v1/pulls/prepare`.
3. Backend mengembalikan `data.pull_id` (66 karakter) dan `data.typed_data`.
4. Browser meminta tanda tangan EIP-712 asli (`eth_signTypedData_v4`) melalui wallet EVM yang sudah terhubung (MetaMask di jaringan Base Sepolia `84532`).
5. Browser mengirim `player_signature` ke `POST /api/v1/pulls/{pull_id}/confirm`.
6. Setelah diterima (`202`), pemain diarahkan ke `/pulls/{pull_id}/receipt` yang menampilkan Pull ID penuh asli.
7. Jika tanda tangan dibatalkan, aplikasi menampilkan status jujur `PREPARED` beserta Pull ID asli dan tombol ulangi tanda tangan / lihat struk.

---

## 8. Pemisahan Status VRF vs Dispense Fisik

Pada `/pulls/{pull_id}/result`:
- **Status Undian (`draw.draw_status`)**: `PREPARED`, `RESERVED`, `PENDING`, `FULFILLED`, `CANCELLED`, `UNKNOWN`.
- **Status Dispense (`dispense.status`)**: `NOT_STARTED`, `PREPARED`, `ACTUATING`, `DISPENSED`, `FAILED`, `UNKNOWN`.
- Status `FULFILLED` **tidak pernah** disimpulkan sebagai `DISPENSED`.
- Hadiah tidak ditampilkan sebelum status undian benar-benar `FULFILLED` dengan `prize_id`.
- Kartu refund hanya tampil bila objek `refund` dari backend tersedia.

---

## 9. Audit Publik (`/verify`)

- Dapat diakses tanpa login.
- Menerima query `?pullId=0x...` dan mendukung pencarian dinamis via `GET /api/v1/pulls/{pull_id}/audit`.
- Memisahkan tampilan menjadi **Ringkasan Pemain** (Bahasa Indonesia sederhana) dan **Detail Audit Teknis** (hash konfigurasi, manifest, VRF request ID, random word, prize ID, block number, tx hash + tombol salin).
- Link **BaseScan Sepolia** (`https://sepolia.basescan.org/tx/{hash}`) hanya muncul bila hash valid 66 karakter hex.

---

## 10. Variabel Lingkungan yang Diperlukan

Konfigurasi pada `backend/.env` (jangan pernah commit nilai rahasia):
- `APP_KEY`, `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`
- `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION`, `MIDTRANS_SIGNATURE_SECRET_KEY`, `MIDTRANS_WEBHOOK_SERVER_KEY` (deprecated legacy fallback), `MIDTRANS_ALLOW_SERVER_KEY_WEBHOOK_FALLBACK=false`
- `CHAIN_ID=84532`, `CONTRACT_ADDRESS`, `RPC_URL`

---

## 11. Keterbatasan & Ketergantungan Teknis (Jujur)

1. **Signer EVM Eksternal (MetaMask)**: Backend saat ini masih mewajibkan alamat EVM terhubung dan tanda tangan EIP-712 dari pemain. Pengalaman pemain sepenuhnya *wallet-free* membutuhkan arsitektur *managed/embedded signer* tambahan yang belum tersedia di repositori ini.
2. **QR Nonce Perangkat**: Nonce harus berasal dari sesi perangkat valid (`/api/v1/device/v1/machines/{code}/sessions`). Browser pemain tidak boleh memakai HMAC secret ESP32.
3. **Midtrans Sandbox**: Pembayaran top-up tetap `PENDING` sampai Midtrans mengirim settlement / verifikasi backend. Aplikasi tidak menyediakan tombol simulasi lunas palsu.
4. **Pengujian Perangkat Fisik ESP32**: Build firmware CI telah ada, namun pengujian aktuator/sensor IR pada ESP32 fisik masih harus dilakukan secara terpisah.
5. **Klaim Audit Blockchain**: Verifikasi on-chain membuktikan integritas pengacakan dan konfigurasi hadiah, namun **tidak membuktikan** settlement fiat ataupun keberhasilan pengeluaran kapsul fisik.

---

## 12. Perbaikan Regresi CI Vite Manifest & Parsing Midtrans

### A. Perbaikan CI GitHub Actions (Vite Manifest)
- **Penyebab Kegagalan**: Layout Blade `layouts/player.blade.php` memuat `@vite(['resources/css/kapsulchain.css', 'resources/js/kapsulchain/app.js'])`, namun job `backend` pada `.github/workflows/ci.yml` sebelumnya menjalankan PHPUnit tanpa membangun aset frontend terlebih dahulu sehingga muncul `ViteManifestNotFoundException` (`backend/public/build/manifest.json` tidak ditemukan).
- **Perbaikan**: Menambahkan langkah `Install backend frontend dependencies and build Vite assets` (`npm ci && npm run build` di direktori `backend/`) pada `.github/workflows/ci.yml` setelah `composer install` dan sebelum `Prepare backend .env and run PHPUnit`.

### B. Parsing Kanonis Respons Midtrans (`data.payment_details`)
- **Struktur Respons Backend (`TopupController::serializeOrder`)**:
  - **QRIS**: `data.payment_details.qr_code_url`, `data.payment_details.qr_string`, `data.payment_details.expires_at`.
  - **Virtual Account**: `data.payment_details.bank_code`, `data.payment_details.va_number`, `data.payment_details.expires_at`.
- **Perbaikan Frontend (`wallet.js` & `wallet.blade.php`)**:
  - `renderInstruction(data)` kini memanggil `resetInstructionDisplay()` di awal untuk mencegah kebocoran instruksi/gambar QRIS/VA/expiry dari order sebelumnya.
  - **QRIS**: menampilkan gambar dari `payment_details.qr_code_url`; jika tidak tersedia tetapi `payment_details.qr_string` ada, menampilkan teks QRIS (`#pi-qris-string-box`) beserta tombol **Salin QRIS**; jika keduanya kosong, menampilkan pesan error `#pi-missing-instruction`.
  - **Virtual Account**: membaca `payment_details.bank_code` (fallback `data.bank_code`), `payment_details.va_number`, dan tombol salin penuh; jika nomor VA belum tersedia, menampilkan `#pi-missing-instruction`.
  - Status otoritatif (`PENDING`, `SETTLED`, `EXPIRED`, `FAILED`, `CANCELLED`, `UNKNOWN_PROVIDER_STATE`) tetap berasal dari backend/webhook Midtrans.

---

## 13. Hasil Pengujian & Build Aktual *(Historical Status — Phase 2)*

> **Catatan Historis**: Bagian ini mencatat kondisi pengujian pada saat Phase 2 selesai. Untuk status verifikasi terkini yang menjadi baseline penelitian, lihat [docs/VERIFICATION_EVIDENCE.md](./VERIFICATION_EVIDENCE.md) dan bagian Ringkasan Status Verifikasi Terbaru di bawah.

- **Vite Production Build** (`npm --prefix backend run build`): **Berhasil** (`415ms`)
  - Menghasilkan `backend/public/build/manifest.json` (`2.21 kB`)
  - `public/build/assets/kapsulchain-uFNlR4uW.css` (`55.48 kB` / gzip `12.60 kB`)
  - `public/build/assets/app-DdclPyhY.js` (`27.58 kB` / gzip `8.79 kB`)
- **PHPUnit Full Suite** (`php backend/artisan optimize:clear && php backend/vendor/bin/phpunit -c backend/phpunit.xml --testdox`): **OK (34 tests, 533 assertions)** (`31.83s`):
  - Mencakup `ApiDatabaseIntegrationTest` (2), `BlockchainRelayerTest` (4), `Esp32MqttIntegrationTest` (7), `ExampleTest` (2), `MidtransIntegrationTest` (10), `PlayerAppIntegrationTest` (8), dan `PullApiTest` (1).
- **Live Midtrans Sandbox Charge & Status API** (`MidtransService::chargeTopup` + `extractPaymentDetails` + `getTransactionStatus`):
  - **QRIS** (`GCH-QA-QRIS-20261213071724`): `201`, `tx_status: pending`, mengembalikan `qr_code_url`, `qr_string`, dan `expires_at`.
  - **BCA VA** (`GCH-QA-VA-20261213071724`): `201`, `tx_status: pending`, mengembalikan `bank_code: bca`, `va_number`, dan `expires_at`.
  - Settlement live melalui simulator pembayaran eksternal belum dilakukan pada tahap ini (tetap `pending` hingga webhook settlement diterima).
- **Perbaikan QA Phase 2**:
  - Memperbaiki toggle visibilitas password di `/login` & `/register` (`data-toggle-pw` di [utils.js](file:///d:/GitHub/blockchain-gacha-prototype/backend/resources/js/kapsulchain/utils.js)).
  - Menambahkan logika navigasi slide `/onboarding` (`Next`, dots, dan transisi ke `/login`).
  - Menghapus checkbox `remember` yang tidak didukung tabel `users` dan memastikan `PlayerAuthController::login()` tidak memicu query `remember_token`.
  - Memperbaiki key ID hadiah pada `pull-confirmation.blade.php` (`$prize['id']`) serta atribut `refund.amount` & `refund.reason_code` pada `result.js`.

---

---

## 15. Phase 3 — Full E2E Verification & Cryptographic Validation *(Historical Status — Phase 3)*

> **Catatan Historis**: Status `BLOCKED` pada Midtrans Live External Settlement dan Live Testnet VRF Draw pada tabel di bawah mencerminkan kondisi saat Phase 3 awal sebelum eksperimen Phase 3.3.1 dan Phase 3.3.2 dijalankan. Lihat [docs/VERIFICATION_EVIDENCE.md](./VERIFICATION_EVIDENCE.md) untuk status terkini.

### A. Ringkasan Metode & Status Pengujian

| Kategori Pengujian | Status | Ringkasan Bukti |
| :--- | :--- | :--- |
| **Cryptographic Signer Ownership (`viem`)** | **PASS** | 10 kasus negatif & replay pada `CryptographicAndTraceabilityTest` (signature salah alamat, 1-char tamper, challenge salah, beda user, beda `chain_id`, beda `signer_address`, format invalid, expired, replay challenge) — seluruhnya ditolak; signature valid (`personal_sign`) berhasil menautkan signer. |
| **Cryptographic EIP-712 Pull Confirmation (`viem`)** | **PASS** | Validasi typed data domain (`chainId=84532`, `verifyingContract`), penolakan signer salah, field tampered (`pullId`, `machineId`, `configVersion`, `chainId`, `verifyingContract`), malformed signature, expired deadline (`409`), replay confirmation (`409`), serta penerimaan signature valid (`202 RESERVED`). |
| **Pull ID Traceability (Threat T5)** | **PASS** | Penelusuran satu Pull ID (66 char) dari `POST /api/v1/pulls/prepare` → DB → `/pulls/{id}/receipt` → `/history` → `/pulls/{id}/result` (`RESERVED` / `NOT_STARTED`) → `/verify` & `GET /api/v1/pulls/{id}/audit`. |
| **Midtrans Webhook Security Fix** | **PASS** | Ditemukan & diperbaiki bug pada `MidtransWebhookController`: sebelumnya tidak memvalidasi field `currency` jika disertakan pada Status API / webhook. Kini mismatch `currency` ditolak (`409 STATUS_MISMATCH`) tanpa mengkredit wallet. |
| **Midtrans Sandbox Live Charge & Status** | **PASS** | Pengujian live terhadap `api.sandbox.midtrans.com` untuk QRIS (`GCH-QA-QRIS-20261213071724`, `201`, `pending`) dan BCA VA (`GCH-QA-VA-20261213071724`, `201`, `pending`). |
| **Midtrans Live External Settlement** | **BLOCKED** | Tidak ada simulator pembayaran eksternal otomatis yang melakukan pembayaran nyata hingga `settlement` pada Sandbox; mekanisme settlement & replay 35× teruji otomatis via `Http::fake` di `MidtransIntegrationTest`. |
| **Browser E2E (Playwright Chromium)** | **PASS** | 3 skenario (`kapsulchain.spec.mjs`) lulus di headless Chromium (`390×844`, `360×800`, `1280×800`), 0 console error, 0 broken image, 0 horizontal overflow, disertai screenshot di `backend/tests/e2e/screenshots/`. Skenario top-up UI memakai `page.route` UI simulation (bukan settlement live). |
| **Base Sepolia Contract Verification** | **PASS** | Verifikasi RPC `https://sepolia.base.org` mengonfirmasi `chainId = 0x14a34` (`84532`) dan bytecode aktif kontrak `GachaAuditDraw` di `0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281` (`code_len = 31204`). |
| **Live Testnet VRF Draw Execution** | **BLOCKED** | `RELAYER_PRIVATE_KEY` dan `BACKEND_SIGNER_KEY` belum dikonfigurasi pada `backend/.env` (`False`), sehingga eksekusi `submitDraw` & VRF fulfillment live tidak dijalankan pada tahap ini. |
| **Physical Hardware ESP32 Dispense** | **NOT TESTED** | Tidak ada perangkat fisik ESP32 & sensor IR yang terhubung pada sesi pengujian ini (MQTT QoS 1 teruji via broker TCP `aedes` di CI/PHPUnit). |

---

---

## 16. Phase 3.1 — E2E CI Integration & Remaining Verification *(Historical Status — Phase 3.1)*

> **Catatan Historis**: Bagian ini mencatat integrasi awal Playwright ke CI pada Phase 3.1 sebelum pembaruan Phase 3.3.x. Lihat [docs/VERIFICATION_EVIDENCE.md](./VERIFICATION_EVIDENCE.md) untuk baseline CI dan evidence terkini.

### A. Integrasi Playwright ke GitHub Actions
- **Perubahan `.github/workflows/ci.yml`**: Pada job `backend` (setelah `PHPUnit`), ditambahkan langkah:
  1. `npx playwright install --with-deps chromium` (`working-directory: backend`)
  2. `npm run test:e2e` (`working-directory: backend`)
  3. `actions/upload-artifact@v4` (`if: always()`) untuk mengunggah `backend/tests/e2e/screenshots` dan `backend/test-results` sebagai artifact `playwright-e2e-artifacts`.
- **Isolasi Test Server (`backend/tests/e2e/start-test-server.mjs`)**: Memakai database terpisah `backend/database/playwright.sqlite`, `APP_ENV=testing`, `CHAIN_ID=84532`, `CONTRACT_ADDRESS=0x9D4b4CcFa2BA944a3291dc2e810aE366A069b281`, dan test-only `BACKEND_SIGNER_KEY` tanpa menyentuh database development.

### B. Temuan & Perbaikan Browser Validation
- **Bug Gambar Rusak Terdeteksi**: Upgrade `assertCleanLayout()` untuk memeriksa `img.naturalWidth > 0 && img.naturalHeight > 0` mengungkap bahwa `machine-daruma.png`, `prize-mint-neko.png`, dan `prize-origami-kitsune.png` sebelumnya berisi respons HTML (`<!doctyp...`) dari URL eksternal, bukan PNG valid. Ketiga aset diganti dengan ilustrasi PNG asli (`89 50 4E 47 0D 0A 1A 0A`).
- **Cakupan Screenshot & Viewport**: 13 screenshot (`01-splash.png` s.d. `13-profile.png`) pada `390×844`, serta verifikasi bebas overflow pada `360×800` dan `1280×800`.

### C. Hasil Pengujian Phase 3.1

| Pengujian | Status | Catatan |
| :--- | :--- | :--- |
| **Playwright E2E (`npm run test:e2e`)** | **PASS** | `4 passed (1.2m)` — mencakup Splash/Onboarding/Auth/Profile, Wallet QRIS & VA (UI simulation `page.route`), Full Pull Flow dengan test wallet `viem` (`personal_sign` + EIP-712 `eth_signTypedData_v4` → `RESERVED` → Receipt → Result → History → Public Verify), serta skenario negatif (pembatalan signature `4001` & nonce invalid `422`). |
| **Laravel PHPUnit Suite** | **PASS** | `38 tests, 600 assertions` |
| **GitHub Actions (Revisi Phase 3.1)** | **NOT TESTED** | Perubahan lokal belum di-commit/push sesuai kontrol perubahan; siap diverifikasi setelah push. |
| **Midtrans Live Settlement** | **BLOCKED** | Charge QRIS & VA live Sandbox berhasil (`201 PENDING`), namun tidak ada simulator settlement eksternal otomatis. |
| **Live Testnet VRF Draw** | **BLOCKED** | `RELAYER_PRIVATE_KEY` & `BACKEND_SIGNER_KEY` testnet belum dikonfigurasi pada `backend/.env`. |
| **Physical ESP32 Hardware** | **NOT TESTED** | Tidak ada perangkat fisik ESP32 terhubung. |

---

---

## 17. Ringkasan Status Verifikasi Terbaru

Untuk rincian lengkap evidence penelitian, hash transaksi, serta baseline CI (`Run #17` & `Run #18`), rujuk dokumen utama [docs/VERIFICATION_EVIDENCE.md](./VERIFICATION_EVIDENCE.md).

| Komponen | Status |
| :--- | :--- |
| Midtrans BCA VA Sandbox Settlement | **COMPLETED** |
| Midtrans QRIS Sandbox Settlement | **BLOCKED** |
| Midtrans Signature Verification Hardening | **COMPLETED** |
| Browser-to-Base-Sepolia VRF | **COMPLETED — DOCUMENTED EVIDENCE** |
| Physical ESP32 Dispensing | **NOT TESTED** |
| Usability Evaluation | **NOT TESTED** |

---

## 14. Menjalankan Aplikasi Secara Lokal

```powershell
# 1. Masuk ke folder backend
cd backend

# 2. Install dependency (jika belum)
npm install

# 3. Build aset Vite (KapsulChain CSS & JS)
npm run build

# 4. Jalankan server Laravel
php artisan serve
```

Untuk pengujian otomatis:
```powershell
php vendor/bin/phpunit --testdox
```
